<?php

use App\Jobs\SendOperatorAlert;
use App\Models\NotificationProvider;
use App\Models\WahaStatus;
use App\Notifications\OperatorAlerts;
use App\Notifications\Providers\WahaWhatsApp;
use App\Notifications\Waha\LocalInstall;
use App\Notifications\Waha\SessionState;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-03 10:00'));
    Queue::fake();
    NotificationProvider::query()->create(['provider' => 'waha', 'enabled' => true, 'settings' => ['base_url' => 'http://waha.example.test:3000', 'api_key' => 'waha_key']]);
    NotificationProvider::query()->create(['provider' => OperatorAlerts::PROVIDER, 'enabled' => true, 'settings' => ['bot_token' => '1:x', 'chat_id' => '-1']]);
    WahaStatus::query()->create(['status' => 'WORKING', 'reachable' => true, 'webhook_secret' => 'hook-secret-key']);
});

function signedWebhook(array $body, string $secret = 'hook-secret-key')
{
    $json = json_encode($body);

    return test()->call('POST', route('waha.webhook'), [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_WEBHOOK_HMAC' => hash_hmac('sha512', $json, $secret),
        'HTTP_X_WEBHOOK_HMAC_ALGORITHM' => 'sha512',
    ], $json);
}

it('takes a signed session status from WAHA', function () {
    signedWebhook(['event' => 'session.status', 'session' => 'default', 'payload' => ['status' => 'SCAN_QR_CODE']])->assertNoContent();

    expect(WahaStatus::current()->status)->toBe('SCAN_QR_CODE')
        ->and(WahaStatus::current()->isConnected())->toBeFalse()
        ->and(WahaStatus::current()->down_since?->equalTo(now()))->toBeTrue();
});

it('refuses a webhook with a wrong or missing signature', function () {
    signedWebhook(['event' => 'session.status', 'session' => 'default', 'payload' => ['status' => 'STOPPED']], 'not-the-key')->assertForbidden();
    $this->postJson(route('waha.webhook'), ['event' => 'session.status', 'session' => 'default', 'payload' => ['status' => 'STOPPED']])->assertForbidden();

    expect(WahaStatus::current()->status)->toBe('WORKING');
});

it('ignores another session\'s events', function () {
    signedWebhook(['event' => 'session.status', 'session' => 'other', 'payload' => ['status' => 'STOPPED']])->assertNoContent();

    expect(WahaStatus::current()->status)->toBe('WORKING');
});

it('marks WAHA unreachable when the check cannot connect', function () {
    Http::fake(fn () => throw new ConnectionException('Connection refused'));

    $this->artisan('waha:check')->assertSuccessful();

    expect(WahaStatus::current()->reachable)->toBeFalse()
        ->and(WahaStatus::current()->down_since?->equalTo(now()))->toBeTrue();
});

it('reads the connected number and name', function () {
    Http::fake(['*/api/sessions/default' => Http::response(['name' => 'default', 'status' => 'WORKING', 'me' => ['id' => '919876543210@c.us', 'pushName' => 'Example ISP']])]);

    $this->artisan('waha:check')->assertSuccessful();

    expect(WahaStatus::current()->phone)->toBe('+919876543210')
        ->and(WahaStatus::current()->push_name)->toBe('Example ISP')
        ->and(WahaStatus::current()->last_checked_at?->equalTo(now()))->toBeTrue();
});

it('alerts once after two minutes down, and again when it is back', function () {
    Http::fake(['*/api/sessions/default' => Http::sequence()
        ->push(['status' => 'SCAN_QR_CODE'])->push(['status' => 'SCAN_QR_CODE'])->push(['status' => 'SCAN_QR_CODE'])->push(['status' => 'WORKING'])]);

    $this->artisan('waha:check');
    $this->travel(1)->minute();
    Queue::assertNotPushed(SendOperatorAlert::class);

    $this->travel(2)->minutes();
    $this->artisan('waha:check');
    $this->artisan('waha:check');
    Queue::assertPushed(SendOperatorAlert::class, 1);
    Queue::assertPushed(SendOperatorAlert::class, fn (SendOperatorAlert $job): bool => str_contains($job->text, 'WhatsApp is disconnected'));

    $this->artisan('waha:check');
    Queue::assertPushed(SendOperatorAlert::class, fn (SendOperatorAlert $job): bool => str_contains($job->text, 'WhatsApp is connected again'));
    expect(WahaStatus::current()->down_since)->toBeNull();
});

it('pauses for a capping until the cycle ends and alerts once', function () {
    Http::fake(['*/api/sessions/default' => Http::response(['status' => 'WORKING', 'capping' => ['cappingStatus' => 'CAPPED', 'cycleEnd' => '2026-12-04T00:00:00Z']])]);

    $this->artisan('waha:check');
    $this->artisan('waha:check');

    expect(WahaStatus::current()->limited_until?->equalTo(CarbonImmutable::parse('2026-12-04T00:00:00Z')))->toBeTrue()
        ->and(WahaStatus::current()->limited_kind)->toBe('capping');
    Queue::assertPushed(SendOperatorAlert::class, fn (SendOperatorAlert $job): bool => str_contains($job->text, 'WhatsApp limited new chats'));
    Queue::assertPushed(SendOperatorAlert::class, 1);
});

it('alerts once when a send is the first to learn WhatsApp limits the number', function () {
    WahaStatus::current()->markHeld(WahaWhatsApp::HELD_TIMELOCK, CarbonImmutable::now(), 900);
    WahaStatus::current()->markHeld(WahaWhatsApp::HELD_TIMELOCK, CarbonImmutable::now(), 900);

    Queue::assertPushed(SendOperatorAlert::class, 1);
    Queue::assertPushed(SendOperatorAlert::class, fn (SendOperatorAlert $job): bool => str_contains($job->text, 'WhatsApp limited new chats'));
});

it('keeps one state row when two first readings save at once', function () {
    WahaStatus::query()->delete();
    $first = WahaStatus::current();
    $second = WahaStatus::current();

    $first->fill(['status' => 'WORKING'])->save();
    $second->fill(['webhook_secret' => 'second-key'])->save();

    expect(WahaStatus::query()->count())->toBe(1)
        ->and(WahaStatus::current()->status)->toBe('WORKING')
        ->and(WahaStatus::current()->webhook_secret)->toBe('second-key');
});

it('checks WAHA every minute without holding up the other scheduled jobs', function () {
    $event = collect(app(Schedule::class)->events())->first(fn ($event): bool => str_contains((string) $event->command, 'waha:check'));

    expect($event->expression)->toBe('* * * * *')
        ->and($event->runInBackground)->toBeTrue();
});

it('ignores a stale or replayed webhook event', function () {
    $event = fn (string $id, CarbonImmutable $at): array => ['id' => $id, 'timestamp' => $at->getTimestampMs(), 'event' => 'session.status', 'session' => 'default', 'payload' => ['status' => 'STOPPED']];

    signedWebhook($event('evt_old', now()->subMinutes(11)))->assertNoContent();
    expect(WahaStatus::current()->status)->toBe('WORKING');

    signedWebhook($event('evt_new', now()))->assertNoContent();
    expect(WahaStatus::current()->status)->toBe('STOPPED');

    WahaStatus::current()->update(['status' => 'WORKING']);
    signedWebhook($event('evt_new', now()))->assertNoContent();
    expect(WahaStatus::current()->status)->toBe('WORKING');
});

it('never restarts, starts or logs out the session by itself', function () {
    Http::fake(['*/api/sessions/default' => Http::response(['status' => 'FAILED'])]);

    $this->artisan('waha:check');

    Http::assertNotSent(fn (Request $request): bool => $request->method() !== 'GET');
});

it('does nothing while WAHA is switched off', function () {
    NotificationProvider::query()->where('provider', 'waha')->update(['enabled' => false]);
    Http::fake();

    $this->artisan('waha:check')->assertSuccessful();

    Http::assertNothingSent();
});

it('registers the panel webhook on the session', function () {
    Http::fake(['*/api/sessions/default' => Http::response(['name' => 'default'])]);
    WahaStatus::current()->update(['webhook_secret' => null]);

    expect(SessionState::register(new WahaWhatsApp(['base_url' => 'http://waha.example.test:3000', 'api_key' => 'waha_key'])))->toBeTrue();

    $secret = WahaStatus::current()->webhook_secret;
    expect($secret)->toHaveLength(48);
    Http::assertSent(fn (Request $request): bool => $request->method() === 'PUT'
        && $request['config']['webhooks'][0]['url'] === route('waha.webhook')
        && $request['config']['webhooks'][0]['events'] === ['session.status']
        && $request['config']['webhooks'][0]['hmac']['key'] === $secret);
});

it('leaves a session that already has the panel webhook alone', function () {
    Http::fake(['*/api/sessions/default' => Http::response(['name' => 'default', 'status' => 'WORKING', 'config' => [
        'webhooks' => [['url' => route('waha.webhook'), 'events' => ['session.status'], 'hmac' => ['key' => 'hook-secret-key']]],
    ]])]);

    expect(SessionState::register(new WahaWhatsApp(['base_url' => 'http://waha.example.test:3000', 'api_key' => 'waha_key'])))->toBeTrue();

    Http::assertNotSent(fn (Request $request): bool => $request->method() !== 'GET');
});

it('keeps the operator\'s own webhooks and settings when adding the panel one', function () {
    Http::fake(['*/api/sessions/default' => Http::response(['name' => 'default', 'status' => 'WORKING', 'config' => [
        'proxy' => ['server' => 'proxy.example.test:3128'],
        'webhooks' => [['url' => 'https://crm.example.test/hook', 'events' => ['message']]],
    ]])]);

    expect(SessionState::register(new WahaWhatsApp(['base_url' => 'http://waha.example.test:3000', 'api_key' => 'waha_key'])))->toBeTrue();

    Http::assertSent(fn (Request $request): bool => $request->method() === 'PUT'
        && $request['config']['proxy']['server'] === 'proxy.example.test:3128'
        && count($request['config']['webhooks']) === 2
        && $request['config']['webhooks'][0]['url'] === 'https://crm.example.test/hook'
        && $request['config']['webhooks'][1]['url'] === route('waha.webhook'));
});

it('does not restart a session WhatsApp is limiting to add the webhook', function () {
    WahaStatus::current()->update(['limited_until' => now()->addHour(), 'limited_kind' => 'timelock']);
    Http::fake(['*/api/sessions/default' => Http::response(['name' => 'default', 'status' => 'WORKING', 'config' => []])]);

    expect(SessionState::register(new WahaWhatsApp(['base_url' => 'http://waha.example.test:3000', 'api_key' => 'waha_key'])))->toBeFalse();

    Http::assertNotSent(fn (Request $request): bool => $request->method() === 'PUT');
});

it('creates and starts the session, with the webhook, on a WAHA that has none', function () {
    Http::fake([
        '*/api/sessions/default' => Http::response(['message' => 'Session not found'], 404),
        '*/api/sessions' => Http::response(['name' => 'default'], 201),
    ]);

    expect(SessionState::register(new WahaWhatsApp(['base_url' => 'http://waha.example.test:3000', 'api_key' => 'waha_key'])))->toBeTrue();

    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/api/sessions')
        && $request['start'] === true && $request['config']['webhooks'][0]['hmac']['key'] === 'hook-secret-key');
});

it('reports a refused webhook registration without throwing', function () {
    Http::fake(fn () => throw new ConnectionException('Connection refused'));

    expect(SessionState::register(new WahaWhatsApp(['base_url' => 'http://waha.example.test:3000', 'api_key' => 'waha_key'])))->toBeFalse();
});

it('knows a WAHA on this server', function () {
    expect(LocalInstall::isLocal('http://127.0.0.1:3000'))->toBeTrue()
        ->and(LocalInstall::isLocal('http://localhost:3000/'))->toBeTrue()
        ->and(LocalInstall::isLocal('https://waha.example.com'))->toBeFalse()
        ->and(LocalInstall::disk(sys_get_temp_dir().'/no-such-waha-dir'))->toBeNull()
        ->and(LocalInstall::disk(sys_get_temp_dir()))->toHaveKeys(['used', 'total']);
});
