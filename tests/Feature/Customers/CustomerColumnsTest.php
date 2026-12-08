<?php

use App\Models\Account;
use App\Models\Role;
use App\Models\User;
use App\Support\Addons\CustomerColumns;
use Illuminate\Support\Collection;
use Livewire\Livewire;

beforeEach(function () {
    $this->actingAs(User::factory()->create());
});

/**
 * Registers a "Widget" column showing a green badge for alice, plain text for bob, and nothing for anyone else.
 */
function registerWidgetColumn(?Closure $visible = null, ?Closure $values = null): void
{
    app(CustomerColumns::class)->register(
        'widget',
        fn (): string => 'Widget',
        $visible ?? fn (User $user): bool => true,
        $values ?? fn (Collection $accounts): array => $accounts->mapWithKeys(fn (Account $account): array => match ($account->username) {
            'alice' => [$account->id => ['text' => 'Widget up', 'color' => 'green']],
            'bob' => [$account->id => 'Widget text'],
            default => [],
        })->all(),
    );
}

it('shows an add-on column after NAS, with a badge or plain text per customer', function () {
    registerWidgetColumn();
    Account::factory()->create(['username' => 'alice']);
    Account::factory()->create(['username' => 'bob']);
    Account::factory()->create(['username' => 'carol']);

    Livewire::test('pages::customers.index')
        ->assertSeeInOrder([__('NAS'), 'Widget'])
        ->assertSeeHtml('dark:text-signal">Widget up</span>')
        ->assertSee('Widget text');
});

it('asks the add-on once for the whole page of customers', function () {
    $calls = [];
    registerWidgetColumn(values: function (Collection $accounts) use (&$calls): array {
        $calls[] = $accounts->pluck('username')->sort()->values()->all();

        return [];
    });
    Account::factory()->create(['username' => 'alice']);
    Account::factory()->create(['username' => 'bob']);

    Livewire::test('pages::customers.index')->assertOk();

    expect($calls)->toBe([['alice', 'bob']]);
});

it('leaves the column out for staff it does not allow', function () {
    registerWidgetColumn(visible: fn (User $user): bool => $user->isAdmin());
    Account::factory()->create(['username' => 'alice']);
    $this->actingAs(User::factory()->role(Role::TECHNICIAN)->create());

    Livewire::test('pages::customers.index')->assertDontSee('Widget');
});

it('shows empty cells when the add-on fails', function () {
    registerWidgetColumn(values: fn (): array => throw new RuntimeException('database gone'));
    Account::factory()->create(['username' => 'alice']);

    Livewire::test('pages::customers.index')->assertOk()->assertSee('alice')->assertSee('Widget');
});

it('shows a badge in a color it does not know as grey', function () {
    registerWidgetColumn(values: fn (Collection $accounts): array => [$accounts->first()->id => ['text' => 'Odd', 'color' => 'purple']]);
    $account = Account::factory()->create();

    $columns = app(CustomerColumns::class)->table(User::query()->first(), collect([$account]));

    expect($columns[0]['cells'][$account->id])->toBe(['text' => 'Odd', 'color' => 'zinc']);
});

it('spans every column with the empty list message', function () {
    registerWidgetColumn();

    Livewire::test('pages::customers.index')->assertSeeHtml('colspan="7"');
});
