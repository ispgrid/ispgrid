<?php

use App\Models\NotificationProvider;
use Illuminate\Support\Facades\DB;

it('saves the local WAHA address and key, encrypted, and leaves WAHA off', function () {
    $file = tempnam(sys_get_temp_dir(), 'waha');
    file_put_contents($file, "# WAHA\nWAHA_API_KEY=abcdefghijABCDEFGHIJ0123456789abcdefghij\nWHATSAPP_DEFAULT_ENGINE=GOWS\n");

    $this->artisan('waha:configure', ['--url' => 'http://127.0.0.1:3000', '--key-file' => $file])->assertSuccessful();

    $row = NotificationProvider::query()->where('provider', 'waha')->sole();
    expect($row->enabled)->toBeFalse()
        ->and($row->settings)->toBe(['base_url' => 'http://127.0.0.1:3000', 'api_key' => 'abcdefghijABCDEFGHIJ0123456789abcdefghij', 'session' => 'default'])
        ->and(DB::table('notification_providers')->where('provider', 'waha')->value('settings'))->not->toContain('abcdefghij');
    unlink($file);
});

it('keeps the switch and the risk tick when run again', function () {
    NotificationProvider::query()->create(['provider' => 'waha', 'enabled' => true, 'settings' => ['base_url' => 'http://old', 'api_key' => 'old', 'risk_accepted_at' => '2026-12-03T10:00:00+00:00', 'risk_accepted_by' => '1']]);
    $file = tempnam(sys_get_temp_dir(), 'waha');
    file_put_contents($file, "WAHA_API_KEY=abcdefghijABCDEFGHIJ0123456789abcdefghij\n");

    $this->artisan('waha:configure', ['--url' => 'http://127.0.0.1:3000', '--key-file' => $file])->assertSuccessful();

    $row = NotificationProvider::query()->where('provider', 'waha')->sole();
    expect($row->enabled)->toBeTrue()
        ->and($row->settings['risk_accepted_at'])->toBe('2026-12-03T10:00:00+00:00')
        ->and($row->settings['base_url'])->toBe('http://127.0.0.1:3000');
    unlink($file);
});

it('refuses a file without a key', function () {
    $file = tempnam(sys_get_temp_dir(), 'waha');
    file_put_contents($file, "WHATSAPP_DEFAULT_ENGINE=GOWS\n");

    $this->artisan('waha:configure', ['--url' => 'http://127.0.0.1:3000', '--key-file' => $file])->assertFailed();

    expect(NotificationProvider::query()->where('provider', 'waha')->exists())->toBeFalse();
    unlink($file);
});
