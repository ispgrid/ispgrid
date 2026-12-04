<?php

use App\Enums\NotificationStatus;
use App\Jobs\SendWahaMessage;
use App\Models\Account;
use App\Models\AppSetting;
use App\Models\NotificationLog;
use App\Models\NotificationProvider;
use App\Models\NotificationRule;
use App\Models\WahaStatus;
use App\Notifications\Notifier;
use App\Notifications\Waha\Pacer;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterval;
use Database\Seeders\AppSettingSeeder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;

beforeEach(function () {
    $this->seed(AppSettingSeeder::class);
    $this->travelTo(CarbonImmutable::parse('2026-12-03 10:00'));
    Sleep::fake();
    NotificationProvider::query()->create(['provider' => 'waha', 'enabled' => true, 'settings' => ['base_url' => 'http://waha.example.test:3000', 'api_key' => 'waha_key']]);
    WahaStatus::query()->create(['status' => 'WORKING', 'reachable' => true]);
    $this->account = Account::factory()->create(['mobile' => '9876543210']);
    $this->rule = NotificationRule::factory()->enabled()->create(['provider' => 'waha', 'trigger' => 'recharge_done', 'trigger_settings' => [], 'approved_text' => 'Hello', 'template' => []]);
});

function wahaLog(array $attributes = []): NotificationLog
{
    return NotificationLog::factory()->create([
        'provider' => 'waha', 'channel' => 'whatsapp', 'to' => '+919876543210', 'preview' => 'Hello Asha',
        'notification_rule_id' => test()->rule->id, 'account_id' => test()->account->id, 'once_key' => 'k'.fake()->unique()->numberBetween(1, 99999),
        ...$attributes,
    ]);
}

function wahaWorks(): void
{
    Http::fake([
        '*/api/contacts/check-exists*' => Http::response(['numberExists' => true, 'chatId' => '919876543210@c.us']),
        '*/api/sendText' => Http::response(['id' => 'w-1'], 201),
        '*' => Http::response([], 201),
    ]);
}

function runWaha(NotificationLog $log): SendWahaMessage
{
    $job = (new SendWahaMessage($log->id))->withFakeQueueInteractions();
    app()->call([$job, 'handle']);

    return $job;
}

it('waits out the rest of the gap, then sends and picks the next gap', function () {
    wahaWorks();
    Sleep::syncWithCarbon();
    WahaStatus::current()->update(['last_sent_at' => now()->subSeconds(10), 'next_gap_seconds' => 40]);

    runWaha($log = wahaLog())->assertNotReleased();

    expect($log->fresh()->status)->toBe(NotificationStatus::Sent)
        ->and($log->fresh()->attempts)->toBe(1)
        ->and(WahaStatus::current()->last_sent_at->equalTo(now()))->toBeTrue()
        ->and(WahaStatus::current()->next_gap_seconds)->toBeGreaterThanOrEqual(30)->toBeLessThanOrEqual(120);
    Sleep::assertSlept(fn (CarbonInterval $duration): bool => (int) $duration->totalSeconds === 30);
});

it('checks the gap again when its wait was cut short, and waits out the rest', function () {
    wahaWorks();
    WahaStatus::current()->update(['last_sent_at' => now()->subSeconds(10), 'next_gap_seconds' => 40]);

    // The faked sleep moves no time, like a worker restart cutting the sleep short.
    runWaha($log = wahaLog())->assertReleased(30);

    expect($log->fresh()->status)->toBe(NotificationStatus::Queued);
    Http::assertNothingSent();
});

it('waits a fresh gap when a Send test went out during the wait', function () {
    wahaWorks();
    Sleep::syncWithCarbon();
    Sleep::whenFakingSleep(fn () => Pacer::recordSend(CarbonImmutable::now()));
    WahaStatus::current()->update(['last_sent_at' => now()->subSeconds(10), 'next_gap_seconds' => 40]);

    runWaha($log = wahaLog())->assertReleased(WahaStatus::current()->next_gap_seconds);

    expect($log->fresh()->status)->toBe(NotificationStatus::Queued);
    Http::assertNothingSent();
});

it('lets a message wait through a WAHA restart without using its tries', function () {
    $down = true;
    Http::fake(function (Request $request) use (&$down) {
        if ($down) {
            throw new ConnectionException('Connection refused');
        }

        return str_contains($request->url(), 'check-exists')
            ? Http::response(['numberExists' => true, 'chatId' => '919876543210@c.us'])
            : Http::response(['id' => 'w-2'], 201);
    });
    $log = wahaLog();

    foreach (range(1, 10) as $minute) {
        runWaha($log)->assertReleased(60);
        $this->travel(1)->minute();
    }

    expect($log->fresh()->attempts)->toBe(0)
        ->and($log->fresh()->status)->toBe(NotificationStatus::Queued)
        ->and(WahaStatus::current()->reachable)->toBeFalse();

    $down = false;
    WahaStatus::current()->update(['reachable' => true, 'status' => 'WORKING']);
    runWaha($log)->assertNotReleased();

    expect($log->fresh()->status)->toBe(NotificationStatus::Sent)
        ->and($log->fresh()->attempts)->toBe(1);
});

it('holds a fifth message to one number in an hour', function () {
    wahaWorks();
    foreach ([50, 40, 30, 20] as $minutesAgo) {
        wahaLog(['status' => NotificationStatus::Sent, 'sent_at' => now()->subMinutes($minutesAgo)]);
    }

    runWaha($log = wahaLog())->assertReleased(10 * 60);

    expect($log->fresh()->status)->toBe(NotificationStatus::Queued);
    Http::assertNothingSent();
});

it('fails a reminder not sent within the day\'s sending hours', function () {
    wahaWorks();
    AppSetting::put('notify_hours_to', '21:00');
    $log = wahaLog(['scheduled' => true]);
    $this->travelTo(CarbonImmutable::parse('2026-12-03 21:05'));

    runWaha($log)->assertNotReleased();

    expect($log->fresh()->status)->toBe(NotificationStatus::Failed)
        ->and($log->fresh()->error)->toBe('Not sent within today\'s sending hours.');
    Http::assertNothingSent();
});

it('pauses reminders while WhatsApp limits new chats, but still sends instant messages', function () {
    wahaWorks();
    WahaStatus::current()->update(['limited_until' => now()->addMinutes(5), 'limited_kind' => 'timelock']);

    runWaha($reminder = wahaLog(['scheduled' => true]))->assertReleased(300);
    runWaha($instant = wahaLog())->assertNotReleased();

    expect($reminder->fresh()->status)->toBe(NotificationStatus::Queued)
        ->and($instant->fresh()->status)->toBe(NotificationStatus::Sent);
});

it('marks WhatsApp limited when WAHA refuses a message with a timelock', function () {
    Http::fake([
        '*/api/contacts/check-exists*' => Http::response(['numberExists' => true, 'chatId' => '919876543210@c.us']),
        '*/api/sendText' => Http::response(['message' => 'timelock'], 463),
        '*' => Http::response([], 201),
    ]);

    runWaha($log = wahaLog())->assertReleased(900);

    expect($log->fresh()->attempts)->toBe(0)
        ->and(WahaStatus::current()->isLimited(CarbonImmutable::now()))->toBeTrue()
        ->and(WahaStatus::current()->limited_kind)->toBe('timelock');
});

it('waits without calling WAHA while the session is disconnected', function () {
    wahaWorks();
    WahaStatus::current()->update(['status' => 'SCAN_QR_CODE', 'down_since' => now()->subMinutes(5)]);

    runWaha($log = wahaLog())->assertReleased(60);

    expect($log->fresh()->status)->toBe(NotificationStatus::Queued);
    Http::assertNothingSent();
});

it('gives up a day after it was queued', function () {
    $log = wahaLog();
    $job = new SendWahaMessage($log->id);

    expect($job->retryUntil()->equalTo($log->created_at->addDay()))->toBeTrue();

    $job->failed(new MaxAttemptsExceededException('timed out'));

    expect($log->fresh()->status)->toBe(NotificationStatus::Failed)
        ->and($log->fresh()->error)->toBe('WhatsApp was disconnected.');
});

it('gives up with the last reason it was held for', function () {
    $log = wahaLog(['error' => 'WhatsApp limited new chats (timelock).']);

    (new SendWahaMessage($log->id))->failed(new MaxAttemptsExceededException('timed out'));

    expect($log->fresh()->error)->toBe('WhatsApp limited new chats (timelock).');
});

it('gives a message retried from the log a fresh day', function () {
    Queue::fake();
    $log = wahaLog(['status' => NotificationStatus::Failed, 'error' => 'API key refused']);
    $this->travel(2)->days();

    app(Notifier::class)->retry($log);

    Queue::assertPushed(SendWahaMessage::class, fn (SendWahaMessage $job): bool => $job->retryUntil()->equalTo(now()->addDay()));
});

it('fails a number that is not on WhatsApp at once', function () {
    Http::fake(['*/api/contacts/check-exists*' => Http::response(['numberExists' => false])]);

    runWaha($log = wahaLog())->assertNotReleased();

    expect($log->fresh()->status)->toBe(NotificationStatus::Failed)
        ->and($log->fresh()->error)->toBe('Not on WhatsApp');
});

it('stops a message whose rule was switched off', function () {
    wahaWorks();
    $this->rule->update(['enabled' => false]);

    runWaha($log = wahaLog())->assertNotReleased();

    expect($log->fresh()->error)->toBe('The rule is switched off or deleted.');
    Http::assertNothingSent();
});

it('counts a Send test as the last send', function () {
    wahaWorks();

    $log = app(Notifier::class)->sendTest($this->rule, '+919876543210');

    expect($log->status)->toBe(NotificationStatus::Sent)
        ->and(WahaStatus::current()->last_sent_at?->equalTo(now()))->toBeTrue();
    Sleep::assertSlept(fn (CarbonInterval $duration): bool => $duration->totalSeconds >= 30, 0);
});

it('counts messages sent to a number in the last hour', function () {
    wahaLog(['status' => NotificationStatus::Sent, 'sent_at' => now()->subMinutes(61)]);
    wahaLog(['status' => NotificationStatus::Sent, 'sent_at' => now()->subMinutes(59)]);
    wahaLog(['status' => NotificationStatus::Failed]);

    expect(Pacer::sentToNumberLastHour('+919876543210', CarbonImmutable::now()))->toBe(1);
});
