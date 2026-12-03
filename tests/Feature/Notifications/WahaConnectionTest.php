<?php

use App\Enums\Permission;
use App\Models\NotificationProvider;
use App\Models\User;
use App\Models\WahaStatus;
use Carbon\CarbonImmutable;
use Database\Seeders\AppSettingSeeder;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed(AppSettingSeeder::class);
    $this->travelTo(CarbonImmutable::parse('2026-12-03 10:00'));
    NotificationProvider::query()->create(['provider' => 'waha', 'enabled' => true, 'settings' => ['base_url' => 'http://waha.example.test:3000', 'api_key' => 'waha_key']]);
    $this->admin = User::factory()->create();
});

describe('red bar', function () {
    it('shows on every page once WhatsApp has been down two minutes', function () {
        WahaStatus::query()->create(['status' => 'SCAN_QR_CODE', 'down_since' => now()->subMinutes(3)]);

        $this->actingAs($this->admin)->get(route('dashboard'))
            ->assertSee('WhatsApp is disconnected. Messages are waiting.')
            ->assertSee('Reconnect now')
            ->assertSee(route('waha.connection'));
    });

    it('stays away for a short blip, from staff who cannot fix it, and while WAHA is off', function () {
        WahaStatus::query()->create(['status' => 'SCAN_QR_CODE', 'down_since' => now()->subMinute()]);
        $this->actingAs($this->admin)->get(route('dashboard'))->assertDontSee('WhatsApp is disconnected');

        WahaStatus::current()->update(['down_since' => now()->subMinutes(3)]);
        $this->actingAs(staffHolding(Permission::ViewCustomers))->get(route('dashboard'))->assertDontSee('WhatsApp is disconnected');

        NotificationProvider::query()->where('provider', 'waha')->update(['enabled' => false]);
        $this->actingAs($this->admin)->get(route('dashboard'))->assertDontSee('WhatsApp is disconnected');
    });

    it('says when WAHA cannot be reached', function () {
        WahaStatus::query()->create(['status' => 'WORKING', 'reachable' => false, 'down_since' => now()->subMinutes(5)]);

        $this->actingAs($this->admin)->get(route('dashboard'))->assertSee('Cannot reach the WAHA server. Messages are waiting.');
    });

    it('shows a limit in amber with when it ends', function () {
        WahaStatus::query()->create(['status' => 'WORKING', 'limited_until' => CarbonImmutable::parse('2026-12-03 14:30'), 'limited_kind' => 'timelock']);

        expect(WahaStatus::bannerFor($this->admin, CarbonImmutable::now()))->toBe(['tone' => 'warning', 'text' => 'WhatsApp limited new chats until 03 Dec 14:30.', 'link' => null]);
    });
});

describe('connection page', function () {
    it('shows the QR to scan while the session waits for one', function () {
        Http::fake([
            '*/api/sessions/default' => Http::response(['name' => 'default', 'status' => 'SCAN_QR_CODE']),
            '*/api/default/auth/qr*' => Http::response(['mimetype' => 'image/png', 'data' => 'iVBORw0KGgo=']),
        ]);

        Livewire::actingAs($this->admin)->test('pages::notifications.waha-connection')
            ->assertSeeHtml('src="data:image/png;base64,iVBORw0KGgo="')
            ->assertSee('Open WhatsApp, Linked devices, Link a device, scan this')
            ->assertDontSee('Start the session');

        expect(WahaStatus::current()->status)->toBe('SCAN_QR_CODE');
    });

    it('shows the connected number and no Start button', function () {
        Http::fake(['*/api/sessions/default' => Http::response(['status' => 'WORKING', 'me' => ['id' => '919876543210@c.us']])]);

        Livewire::actingAs($this->admin)->test('pages::notifications.waha-connection')->assertDontSee('Start the session')->assertSee('+919876543210');
    });

    it('starts a stopped session on the operator\'s click', function () {
        Http::fake(['*/api/sessions/default' => Http::response(['status' => 'STOPPED']), '*' => Http::response([], 201)]);
        Livewire::actingAs($this->admin)->test('pages::notifications.waha-connection')->assertSee('Start the session')
            ->call('start');
        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/api/sessions/default/start'));
    });

    it('restarts a failed session, which WAHA still counts as running, for a fresh QR', function () {
        Http::fake(['*/api/sessions/default' => Http::response(['status' => 'FAILED']), '*' => Http::response([], 201)]);

        Livewire::actingAs($this->admin)->test('pages::notifications.waha-connection')
            ->assertSee('The QR code ran out before it was scanned, or WhatsApp dropped the link.')
            ->call('start')->assertDispatched('toast', message: 'Starting the session.', variant: 'success');

        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/api/sessions/default/restart'));
        Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/api/sessions/default/start'));
    });

    it('offers Start for a session WAHA does not have yet, and creates it with the webhook', function () {
        Http::fake([
            '*/api/sessions/default/start' => Http::response(['message' => 'Session not found'], 404),
            '*/api/sessions/default' => Http::response(['message' => 'Session not found'], 404),
            '*/api/sessions' => Http::response(['name' => 'default', 'status' => 'STARTING'], 201),
        ]);

        Livewire::actingAs($this->admin)->test('pages::notifications.waha-connection')
            ->assertSee('Stopped')->assertDontSee('Cannot reach the WAHA server')->assertSee('Start the session')
            ->call('start')->assertDispatched('toast', message: 'Starting the session.', variant: 'success');

        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/api/sessions')
            && $request['name'] === 'default' && $request['start'] === true
            && $request['config']['webhooks'][0]['url'] === route('waha.webhook'));
    });

    it('only says it started or logged out when WAHA did', function () {
        Http::fake(['*/api/sessions/default' => Http::response(['status' => 'STOPPED']), '*' => Http::response(['message' => 'boom'], 500)]);

        Livewire::actingAs($this->admin)->test('pages::notifications.waha-connection')
            ->call('start')->assertNotDispatched('toast', message: 'Starting the session.', variant: 'success')
            ->assertDispatched('toast', message: 'WAHA did not do it: HTTP 500.', variant: 'danger')
            ->call('logout')->assertNotDispatched('toast', message: 'Logged out. Link a number to send again.', variant: 'success');
    });

    it('says the API key is refused, not that WAHA cannot be reached', function () {
        Http::fake(['*/api/sessions/default' => Http::response(['message' => 'Unauthorized'], 401)]);

        Livewire::actingAs($this->admin)->test('pages::notifications.waha-connection')
            ->assertSee('WAHA refused the API key.')->assertDontSee('Cannot reach the WAHA server');

        $this->artisan('waha:check');
        expect(WahaStatus::current()->label())->toBe('WAHA refused the API key.');
    });

    it('logs out only when asked, never on opening the page', function () {
        Http::fake(['*/api/sessions/default' => Http::response(['status' => 'WORKING']), '*' => Http::response([], 201)]);

        $page = Livewire::actingAs($this->admin)->test('pages::notifications.waha-connection');
        Http::assertNotSent(fn (Request $request): bool => $request->method() === 'POST');

        $page->call('logout');
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/api/sessions/default/logout'));
    });

    it('gives a pairing code for a phone number', function () {
        Http::fake([
            '*/api/sessions/default' => Http::response(['status' => 'SCAN_QR_CODE']),
            '*/api/default/auth/qr*' => Http::response(['mimetype' => 'image/png', 'data' => 'iVBORw0KGgo=']),
            '*/api/default/auth/request-code' => Http::response(['code' => 'ABCD-EFGH']),
        ]);

        Livewire::actingAs($this->admin)->test('pages::notifications.waha-connection')
            ->set('pairingPhone', '9876543210')->call('requestCode')->assertHasNoErrors()->assertSee('ABCD-EFGH');

        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/auth/request-code') && $request['phoneNumber'] === '919876543210');
    });

    it('is only for staff who manage providers', function () {
        $this->actingAs(staffHolding(Permission::ViewCustomers))->get(route('waha.connection'))->assertForbidden();
    });

    it('is in the menu while WAHA is on', function () {
        Http::fake(['*' => Http::response(['status' => 'WORKING'])]);

        $this->actingAs($this->admin)->get(route('dashboard'))->assertSee(route('waha.connection'));
        NotificationProvider::query()->where('provider', 'waha')->update(['enabled' => false]);
        $this->actingAs($this->admin)->get(route('dashboard'))->assertDontSee(route('waha.connection'));
    });
});
