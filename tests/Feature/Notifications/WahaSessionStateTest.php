<?php

use App\Jobs\SendOperatorAlert;
use App\Models\NotificationProvider;
use App\Models\WahaStatus;
use App\Notifications\OperatorAlerts;
use App\Notifications\Providers\WahaWhatsApp;
use App\Notifications\Waha\LocalInstall;
use App\Notifications\Waha\SessionState;
use Carbon\CarbonImmutable;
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
