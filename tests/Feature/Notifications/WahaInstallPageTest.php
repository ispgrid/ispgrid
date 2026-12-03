<?php

use App\Enums\Permission;
use App\Models\AppSetting;
use App\Models\User;
use App\Support\Setup\FirstRunSetup;
use Database\Seeders\AppSettingSeeder;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed(AppSettingSeeder::class);
    $this->actingAs(User::factory()->create());
    config(['ispgrid.version' => 'v0.1.29']);
    AppSetting::put(FirstRunSetup::RADIUS_IP, '203.0.113.7');
});

it('shows the risks and needs before anything else', function () {
    $this->get(route('waha.install'))->assertOk()
        ->assertSee('300 active customers')
        ->assertSee('500 MB of memory')
        ->assertSee('3 GB of disk')
        ->assertDontSee('sudo ispgrid waha install');
});

it('gives the commands only after the operator agrees', function () {
    Livewire::test('pages::notifications.waha-install')
        ->assertDontSee('sudo ispgrid waha install')
        ->assertDontSee('install.sh')
        ->set('agreed', true)
        ->assertSee('sudo ispgrid waha install')
        ->assertSee('curl -fsSL https://raw.githubusercontent.com/ispgrid/ispgrid/v0.1.29/deploy/waha/install.sh | sudo bash -s -- --panel-ip 203.0.113.7');
});

it('takes another address for the panel and refuses one that is not an IP', function () {
    Livewire::test('pages::notifications.waha-install')->set('agreed', true)
        ->set('panelIp', '198.51.100.20')->assertSee('--panel-ip 198.51.100.20')
        ->set('panelIp', '1.2.3.4; reboot')->assertDontSee('reboot')->assertSee('--panel-ip PANEL_IP');
});

it('uses the master branch on a development checkout', function () {
    config(['ispgrid.version' => 'dev']);

    Livewire::test('pages::notifications.waha-install')->set('agreed', true)
        ->assertSee('https://raw.githubusercontent.com/ispgrid/ispgrid/master/deploy/waha/install.sh');
});

it('is only for staff who manage providers', function () {
    $this->actingAs(staffHolding(Permission::ViewCustomers))->get(route('waha.install'))->assertForbidden();
});
