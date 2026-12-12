<?php

use App\Enums\DashboardLayout;
use App\Models\AppSetting;
use App\Models\User;
use Database\Seeders\AppSettingSeeder;
use Database\Seeders\RadiusSettingSeeder;
use Livewire\Livewire;

it('opens on the command center when nothing is chosen', function () {
    expect(DashboardLayout::for(User::factory()->create()))->toBe(DashboardLayout::Command);
});

it('uses the app default for staff who have not chosen', function () {
    AppSetting::put(DashboardLayout::SETTING, 'money');

    expect(DashboardLayout::for(User::factory()->create()))->toBe(DashboardLayout::Money);
});

it('lets a staff member\'s own layout win over the app default', function () {
    AppSetting::put(DashboardLayout::SETTING, 'money');

    expect(DashboardLayout::for(User::factory()->create(['dashboard_layout' => 'network'])))->toBe(DashboardLayout::Network);
});

it('falls back to the command center when a stored layout no longer exists', function () {
    AppSetting::put(DashboardLayout::SETTING, 'gone');

    expect(DashboardLayout::for(User::factory()->create(['dashboard_layout' => 'also-gone'])))->toBe(DashboardLayout::Command);
});

it('saves the app default on App settings', function () {
    $this->seed(AppSettingSeeder::class);
    $this->seed(RadiusSettingSeeder::class);
    $this->actingAs(User::factory()->create());

    Livewire::test('pages::system.app-settings')
        ->assertSet('dashboard_layout', 'command')
        ->set('dashboard_layout', 'briefing')
        ->call('save')
        ->assertHasNoErrors();

    expect(AppSetting::valueOf(DashboardLayout::SETTING))->toBe('briefing');
});

it('refuses an unknown app default', function () {
    $this->seed(AppSettingSeeder::class);
    $this->seed(RadiusSettingSeeder::class);
    $this->actingAs(User::factory()->create());

    Livewire::test('pages::system.app-settings')
        ->set('dashboard_layout', 'fancy')
        ->call('save')
        ->assertHasErrors(['dashboard_layout']);
});

it('lets staff pick their own layout on Appearance and go back to the default', function () {
    AppSetting::put(DashboardLayout::SETTING, 'renewals');
    $user = User::factory()->create();
    $this->actingAs($user);

    $page = Livewire::test('pages::settings.appearance')
        ->assertSee('Use the default (Renewals radar)')
        ->call('chooseLayout', 'network')
        ->assertSet('dashboardLayout', 'network');

    expect($user->fresh()->dashboard_layout)->toBe('network');

    $page->call('chooseLayout', '')->assertSet('dashboardLayout', '');

    expect($user->fresh()->dashboard_layout)->toBeNull();
});

it('ignores an unknown layout picked on Appearance', function () {
    $user = User::factory()->create(['dashboard_layout' => 'money']);
    $this->actingAs($user);

    Livewire::test('pages::settings.appearance')->call('chooseLayout', 'fancy')->assertHasErrors(['dashboardLayout']);

    expect($user->fresh()->dashboard_layout)->toBe('money');
});
