<?php

use App\Enums\DashboardLayout;
use App\Enums\Permission;
use App\Models\AppSetting;
use App\Models\User;
use App\Support\Addons\DashboardCards;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-10 12:00:00'));
    AppSetting::put(DashboardLayout::SETTING, 'classic');
    $this->actingAs(staffHolding(...Permission::cases()));
});

it('shows an add-on card in its group, after core cards', function () {
    app(DashboardCards::class)->register('widgets', 'customers', fn (User $user): array => [
        'label' => 'Widgets offline', 'value' => 1234, 'href' => '/widgets', 'icon' => 'signal',
    ]);

    Livewire::test('pages::dashboard')
        ->assertSeeInOrder(['Customers', 'Online now', 'Widgets offline', '1,234', 'Renewals'])
        ->assertSeeHtml('href="/widgets"');
});

it('keeps a text value as it is', function () {
    app(DashboardCards::class)->register('widgets', 'customers', fn (): array => ['label' => 'Widgets', 'value' => '12 of 40']);

    Livewire::test('pages::dashboard')->assertSee('12 of 40');
});

it('leaves out a card whose closure returns null', function () {
    app(DashboardCards::class)->register('widgets', 'customers', fn (User $user): ?array => $user->isAdmin() ? ['label' => 'Widgets', 'value' => 1] : null);
    $this->actingAs(staffHolding(Permission::ViewCustomers));

    Livewire::test('pages::dashboard')->assertDontSee('Widgets');
});

it('turns the Needs attention heading red for an add-on card with a warning tone', function () {
    app(DashboardCards::class)->register('widgets', 'attention', fn (): array => ['label' => 'Widgets offline', 'value' => 3, 'tone' => 'amber']);

    expect(Livewire::test('pages::dashboard')->instance()->attentionUrgent)->toBeTrue();
});

it('shows a card with a tone it does not know as neutral', function () {
    app(DashboardCards::class)->register('widgets', 'attention', fn (): array => ['label' => 'Widgets offline', 'value' => 3, 'tone' => 'purple']);

    $cards = app(DashboardCards::class)->for(User::query()->first());

    expect($cards['attention'][0]['tone'])->toBe('neutral')
        ->and(Livewire::test('pages::dashboard')->instance()->attentionUrgent)->toBeFalse();
});

it('shows a card with an icon core does not have without an icon', function () {
    app(DashboardCards::class)->register('widgets', 'customers', fn (): array => ['label' => 'Widgets', 'value' => 1, 'icon' => 'no-such-icon']);

    Livewire::test('pages::dashboard')->assertOk()->assertSee('Widgets');
});

it('still opens the dashboard when an add-on card fails', function () {
    app(DashboardCards::class)->register('broken', 'customers', fn (): array => throw new RuntimeException('database gone'));
    app(DashboardCards::class)->register('widgets', 'customers', fn (): array => ['label' => 'Widgets', 'value' => 1]);

    Livewire::test('pages::dashboard')->assertOk()->assertSee('Widgets');
});

it('orders add-on cards within a group', function () {
    app(DashboardCards::class)->register('second', 'money', fn (): array => ['label' => 'Second', 'value' => 2], 20);
    app(DashboardCards::class)->register('first', 'money', fn (): array => ['label' => 'First', 'value' => 1], 10);

    expect(array_column(app(DashboardCards::class)->for(User::query()->first())['money'], 'label'))->toBe(['First', 'Second']);
});

it('refuses a group the dashboard does not have', function () {
    app(DashboardCards::class)->register('widgets', 'sidebar', fn (): array => ['label' => 'Widgets', 'value' => 1]);
})->throws(InvalidArgumentException::class);
