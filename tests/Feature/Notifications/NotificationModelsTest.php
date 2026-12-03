<?php

use App\Enums\NotificationChannel;
use App\Enums\NotificationStatus;
use App\Models\Account;
use App\Models\NotificationLog;
use App\Models\NotificationProvider;
use App\Models\NotificationRule;
use App\Models\WahaStatus;
use App\Notifications\Attachment;
use App\Notifications\NotificationRegistry;
use App\Notifications\SendResult;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\Models\Activity;
use Tests\Feature\Notifications\FakeTextProvider;

it('stores provider settings encrypted', function () {
    NotificationProvider::query()->create(['provider' => 'wacrm', 'enabled' => true, 'settings' => ['api_key' => 'wacrm_live_secret']]);

    expect(DB::table('notification_providers')->value('settings'))->not->toContain('wacrm_live_secret')
        ->and(NotificationProvider::settingsFor('wacrm'))->toBe(['api_key' => 'wacrm_live_secret'])
        ->and(NotificationProvider::settingsFor('msg91'))->toBe([])
        ->and(NotificationProvider::enabledKeys())->toBe(['wacrm']);
});

it('refuses a second log row with the same once-key', function () {
    NotificationLog::factory()->create(['once_key' => 'rule:1:account:1:expiry:x']);

    expect(fn () => NotificationLog::factory()->create(['once_key' => 'rule:1:account:1:expiry:x']))
        ->toThrow(UniqueConstraintViolationException::class);
});

it('builds the provider message from a log row', function () {
    $log = NotificationLog::factory()->create([
        'to' => '+919876543210', 'template' => ['name' => 'recharge_success', 'language' => 'en'],
        'values' => ['2000.00', '25M'], 'preview' => 'Paid 2000.00',
    ]);

    $message = $log->toMessage();

    expect($message->to)->toBe('+919876543210')
        ->and($message->template)->toBe(['name' => 'recharge_success', 'language' => 'en'])
        ->and($message->values)->toBe(['2000.00', '25M'])
        ->and($message->reference)->toBe((string) $log->id);
});

it('keeps a rule with its casts and logs its changes', function () {
    $rule = NotificationRule::factory()->create(['trigger_settings' => ['days' => 3], 'values' => ['customer_name', 'expiry_date']]);

    expect($rule->fresh()->trigger_settings)->toBe(['days' => 3])
        ->and($rule->fresh()->values)->toBe(['customer_name', 'expiry_date'])
        ->and($rule->fresh()->enabled)->toBeFalse()
        ->and(Activity::query()->where('subject_type', $rule->getMorphClass())->where('subject_id', $rule->id)->count())->toBe(1);
});

it('gives customers reminders unless switched off', function () {
    expect(Account::factory()->create()->fresh()->notifications_off)->toBeFalse();
});

it('casts the log channel and status', function () {
    $log = NotificationLog::factory()->create();

    expect($log->fresh()->channel)->toBe(NotificationChannel::Sms)
        ->and($log->fresh()->status)->toBe(NotificationStatus::Queued);
});

it('keeps a rule\'s other wordings and attach switch', function () {
    $rule = NotificationRule::factory()->create(['other_texts' => ['A {1}', 'B {1}'], 'attach_document' => false]);

    expect($rule->fresh()->other_texts)->toBe(['A {1}', 'B {1}'])
        ->and($rule->fresh()->attach_document)->toBeFalse()
        ->and(NotificationRule::factory()->create()->fresh()->attach_document)->toBeTrue();
});

it('keeps what a message is about', function () {
    $log = NotificationLog::factory()->create(['payment_ids' => [4, 7], 'scheduled' => true]);

    expect($log->fresh()->payment_ids)->toBe([4, 7])
        ->and($log->fresh()->scheduled)->toBeTrue()
        ->and($log->fresh()->recharge_id)->toBeNull();
});

it('gives rule-text providers the text to send with the password back in', function () {
    app(NotificationRegistry::class)->registerProvider(FakeTextProvider::class);
    $log = NotificationLog::factory()->create([
        'provider' => 'faketext', 'preview' => 'Your password is ********', 'values' => ['********'],
        'has_secret' => true, 'secret' => 'Pw12345',
    ]);

    $message = $log->toMessage();

    expect($message->text)->toBe('Your password is Pw12345')
        ->and($log->fresh()->preview)->toBe('Your password is ********');
});

it('gives template providers no text', function () {
    $log = NotificationLog::factory()->create(['provider' => 'wacrm', 'preview' => 'Paid 2000.00']);

    expect($log->toMessage()->text)->toBeNull()
        ->and($log->toMessage()->attachments)->toBe([]);
});

it('knows when the WhatsApp session is connected or limited', function () {
    $now = CarbonImmutable::parse('2026-12-03 10:00');
    $state = WahaStatus::current();

    expect($state->exists)->toBeFalse()
        ->and($state->isConnected())->toBeFalse();

    $state->fill(['status' => 'WORKING', 'reachable' => true, 'limited_until' => $now->addMinutes(5)])->save();

    expect(WahaStatus::current()->isConnected())->toBeTrue()
        ->and(WahaStatus::current()->isLimited($now))->toBeTrue()
        ->and(WahaStatus::current()->isLimited($now->addMinutes(6)))->toBeFalse();
});

it('holds a WAHA wait apart from a failure', function () {
    $held = SendResult::held('Cannot reach the WAHA server.', 60, 'unreachable');

    expect($held->sent)->toBeFalse()
        ->and($held->held)->toBeTrue()
        ->and($held->heldKind)->toBe('unreachable')
        ->and($held->retryAfterSeconds)->toBe(60)
        ->and(SendResult::failed('x')->held)->toBeFalse();
});

it('carries a PDF as base64', function () {
    expect((new Attachment('Invoice-1.pdf', 'application/pdf', '%PDF-1.4'))->base64())->toBe(base64_encode('%PDF-1.4'));
});
