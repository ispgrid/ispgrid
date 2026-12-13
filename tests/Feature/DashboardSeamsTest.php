<?php

use App\Enums\DashboardLayout;
use App\Enums\Permission;
use App\Models\AppSetting;
use App\Models\User;
use App\Support\Addons\DashboardAttention;
use App\Support\Addons\DashboardPanels;
use Illuminate\Support\Facades\Exceptions;
use Livewire\Livewire;
use Tests\Fixtures\FixtureDashboardPanel;

beforeEach(function () {
    AppSetting::put('backup.last_finished_at', now()->subHour()->toIso8601String());
    Livewire::component('fixture-panel', FixtureDashboardPanel::class);
});

it('puts add-on attention items in the attention list, red first', function () {
    app(DashboardAttention::class)->register('fiber', fn (User $user): array => [
        ['title' => 'Routers with a weak signal', 'value' => 1200, 'detail' => 'Below -27 dBm', 'href' => '/fiber/weak', 'icon' => 'signal'],
        ['title' => 'Routers offline', 'value' => 3, 'tone' => 'red'],
    ]);
    $this->actingAs(staffHolding(...Permission::cases()));

    $items = Livewire::test('pages::dashboard')->instance()->attentionItems;

    expect($items)->toBe([
        ['key' => 'addon-fiber-2', 'value' => '3', 'title' => 'Routers offline', 'detail' => null, 'href' => null, 'tone' => 'red', 'icon' => 'exclamation-triangle', 'area' => 'addon'],
        ['key' => 'addon-fiber', 'value' => '1,200', 'title' => 'Routers with a weak signal', 'detail' => 'Below -27 dBm', 'href' => '/fiber/weak', 'tone' => 'amber', 'icon' => 'signal', 'area' => 'addon'],
    ]);
});

it('leaves out add-on attention items with nothing to show', function () {
    app(DashboardAttention::class)->register('quiet', fn (User $user): array => [
        ['title' => 'Nothing', 'value' => 0],
        ['value' => 4],
        ['title' => 'Unknown tone', 'value' => 2, 'tone' => 'purple', 'icon' => 'not-an-icon'],
    ]);
    $this->actingAs(staffHolding(...Permission::cases()));

    expect(Livewire::test('pages::dashboard')->instance()->attentionItems)->toBe([
        ['key' => 'addon-quiet-3', 'value' => '2', 'title' => 'Unknown tone', 'detail' => null, 'href' => null, 'tone' => 'amber', 'icon' => 'exclamation-triangle', 'area' => 'addon'],
    ]);
});

it('still opens the dashboard when add-on attention fails', function () {
    Exceptions::fake();
    app(DashboardAttention::class)->register('broken', fn (): array => throw new RuntimeException('database gone'));
    $this->actingAs(staffHolding(...Permission::cases()));

    expect(Livewire::test('pages::dashboard')->assertOk()->instance()->attentionItems)->toBe([]);
    Exceptions::assertReported(RuntimeException::class);
});

it('refuses an attention key with other characters', function () {
    app(DashboardAttention::class)->register('Fiber items', fn (): array => []);
})->throws(InvalidArgumentException::class);

it('shows add-on attention in every layout', function (DashboardLayout $layout) {
    AppSetting::put(DashboardLayout::SETTING, $layout->value);
    app(DashboardAttention::class)->register('fiber', fn (User $user): array => [['title' => 'Routers offline', 'value' => 3, 'tone' => 'red']]);
    $this->actingAs(staffHolding(...Permission::cases()));

    Livewire::test('pages::dashboard')->assertSee('Routers offline');
})->with(DashboardLayout::cases());

it('shows an add-on panel in every layout, to staff it is shown to', function (DashboardLayout $layout) {
    AppSetting::put(DashboardLayout::SETTING, $layout->value);
    app(DashboardPanels::class)->register('fixture-panel', fn (User $user): bool => $user->name === 'Asha');
    $this->actingAs(tap(staffHolding(...Permission::cases()))->update(['name' => 'Asha']));

    $this->get(route('dashboard'))->assertOk()->assertSee('Fixture panel for Asha');
})->with(DashboardLayout::cases());

it('leaves a panel out for staff it is not shown to, or when it fails', function () {
    Exceptions::fake();
    app(DashboardPanels::class)->register('fixture-panel', fn (User $user): bool => false);
    Livewire::component('broken-panel', FixtureDashboardPanel::class);
    app(DashboardPanels::class)->register('broken-panel', fn (User $user): bool => throw new RuntimeException('database gone'));
    $this->actingAs(staffHolding(...Permission::cases()));

    $this->get(route('dashboard'))->assertOk()->assertDontSee('Fixture panel');
    Exceptions::assertReported(RuntimeException::class);
});

it('lists the panels in their order, with their width', function () {
    app(DashboardPanels::class)->register('second-panel', fn (): bool => true, 20, wide: true);
    app(DashboardPanels::class)->register('fixture-panel', fn (): bool => true, 10);

    expect(app(DashboardPanels::class)->for(User::factory()->create()))->toBe([
        ['component' => 'fixture-panel', 'wide' => false],
        ['component' => 'second-panel', 'wide' => true],
    ]);
});
