<?php

use App\Models\Account;
use App\Support\Addons\SelfcareSections;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;
use Tests\Fixtures\FixtureSelfcareSection;

beforeEach(function () {
    turnSelfcareOn();
    Livewire::component('fixture-section', FixtureSelfcareSection::class);
});

it('shows an add-on section on the Selfcare home, for the customer who is logged in', function () {
    app(SelfcareSections::class)->register('fixture-section', fn (Account $account): bool => true);
    Account::factory()->selfcare()->create(['username' => 'other']);
    actingAsCustomer(Account::factory()->selfcare()->create(['username' => 'kushal']));

    $this->get(route('selfcare.dashboard'))->assertOk()
        ->assertSeeInOrder(['Fixture section for kushal', __('Change selfcare password')])
        ->assertDontSee('Fixture section for other');
});

it('leaves a section out for a customer it is not shown to', function () {
    app(SelfcareSections::class)->register('fixture-section', fn (Account $account): bool => $account->username !== 'kushal');
    actingAsCustomer(Account::factory()->selfcare()->create(['username' => 'kushal']));

    $this->get(route('selfcare.dashboard'))->assertOk()->assertDontSee('Fixture section');
});

it('lists the sections in their order', function () {
    Livewire::component('second-section', FixtureSelfcareSection::class);
    app(SelfcareSections::class)->register('second-section', fn (): bool => true, 20);
    app(SelfcareSections::class)->register('fixture-section', fn (): bool => true, 10);

    expect(app(SelfcareSections::class)->for(Account::factory()->create()))->toBe(['fixture-section', 'second-section']);
});

it('sends a visitor without a Selfcare login away from an add-on page behind the selfcare middleware', function () {
    Route::middleware(['web', 'selfcare'])->get('selfcare/fixture/page', fn (): string => 'Add-on page')->name('selfcare.fixture.page');

    $this->get('/selfcare/fixture/page')->assertRedirect(route('selfcare.login'));

    actingAsCustomer(Account::factory()->selfcare()->create());
    $this->get('/selfcare/fixture/page')->assertOk()->assertSee('Add-on page');
});
