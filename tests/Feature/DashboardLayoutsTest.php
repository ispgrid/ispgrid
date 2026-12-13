<?php

use App\Enums\DashboardLayout;
use App\Enums\Permission;
use App\Models\AppSetting;
use App\Models\User;
use App\Support\Addons\DashboardCards;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

beforeEach(fn () => $this->travelTo(Carbon::parse('2026-10-10 12:00:00')));

it('opens each layout on an empty database', function (DashboardLayout $layout) {
    AppSetting::put(DashboardLayout::SETTING, $layout->value);
    $this->actingAs(staffHolding(...Permission::cases()));

    Livewire::test('pages::dashboard')->assertOk()->assertSeeHtml('data-layout="'.$layout->value.'"');
})->with(DashboardLayout::cases());

it('opens the layout the staff member picked', function () {
    AppSetting::put(DashboardLayout::SETTING, 'money');
    $this->actingAs(User::factory()->create(['dashboard_layout' => 'network']));

    Livewire::test('pages::dashboard')->assertSeeHtml('data-layout="network"')->assertDontSeeHtml('data-layout="money"');
});

it('shows add-on cards in every layout', function (DashboardLayout $layout) {
    AppSetting::put(DashboardLayout::SETTING, $layout->value);
    $this->actingAs(staffHolding(...Permission::cases()));
    app(DashboardCards::class)->register('kyc-missing', 'attention', fn (User $user): array => ['label' => 'KYC missing', 'value' => 4, 'tone' => 'amber']);

    Livewire::test('pages::dashboard')->assertSee('KYC missing');
})->with(DashboardLayout::cases());

it('gives every figure a key the layouts can pick it by', function () {
    turnInvoicingOn();
    $this->actingAs(staffHolding(...Permission::cases()));

    expect(array_keys(Livewire::test('pages::dashboard')->instance()->figures))->toContain(
        'expired', 'expiring', 'disabled', 'total', 'online', 'active', 'expiring-today', 'without-renewal', 'renewed-today',
        'new-today', 'new-month', 'static-ip', 'collected-today', 'collected-month', 'collected-last-month', 'invoiced-month',
        'invoiced-last-month', 'dues',
    );
});

it('keys the sales figures when invoicing is off, and leaves money out without View sales', function () {
    $this->actingAs(staffHolding(...Permission::cases()));
    expect(Livewire::test('pages::dashboard')->instance()->figures)->toHaveKeys(['sales-today', 'sales-month', 'sales-last-month']);

    $this->actingAs(staffHolding(Permission::ViewCustomers));
    expect(Livewire::test('pages::dashboard')->instance()->figures)->not->toHaveKey('sales-today')->not->toHaveKey('dues');
});
