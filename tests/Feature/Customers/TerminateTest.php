<?php

use App\Actions\Customers\RechargeAccount;
use App\Actions\Customers\TerminateAccount;
use App\Billing\ChargeOptions;
use App\Billing\PaymentInput;
use App\Billing\TerminationInvoice;
use App\Enums\AccountStatus;
use App\Enums\InvoiceStatus;
use App\Enums\Permission;
use App\Enums\ServiceType;
use App\Enums\TerminateInvoice;
use App\Models\Account;
use App\Models\Invoice;
use App\Models\PaymentMethod;
use App\Models\Plan;
use App\Models\Recharge;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-10 14:30:00'));
    $this->actingAs(staffHolding(...Permission::cases()));
    turnInvoicingOn();
    $this->plan = Plan::factory()->create(['slug' => 'home', 'name' => 'Home 25', 'price' => 500]);
    $this->account = Account::factory()->create([
        'username' => 'alice', 'plan_id' => $this->plan->id, 'expiry' => '2026-10-01 00:00:00', 'status_id' => AccountStatus::Active,
    ]);
});

function rechargeForTermination(?string $paid = null): Recharge
{
    $payment = $paid === null ? null : new PaymentInput(PaymentMethod::query()->where('name', 'Cash')->sole()->id, $paid, null, now(), null);

    return app(RechargeAccount::class)->handle(test()->account->id, test()->plan->id, Carbon::parse('2026-11-09 14:30'), '500', null,
        charge: new ChargeOptions(payment: $payment));
}

it('ends the plan now and keeps the unpaid invoice by default', function () {
    $recharge = rechargeForTermination();
    $this->travelTo(Carbon::parse('2026-10-20 15:30:00'));

    app(TerminateAccount::class)->handle($this->account->id, 'Moved away');

    $entry = Activity::query()->where('event', 'terminated')->sole();
    expect($this->account->fresh())
        ->status_id->toBe(AccountStatus::Terminated)
        ->plan_id->toBeNull()
        ->expiry->format('Y-m-d H:i')->toBe('2026-10-20 15:30')
        ->and($recharge->invoice->fresh()->status)->toBe(InvoiceStatus::Unpaid)
        ->and($recharge->fresh()->amount)->toBe('590.00')
        ->and($entry->attribute_changes['old'])->toEqual(['status' => 'Active', 'plan' => 'Home 25', 'expiry' => '2026-11-09 14:30'])
        ->and($entry->attribute_changes['attributes'])->toEqual(['status' => 'Terminated', 'note' => 'Moved away', 'expiry' => '2026-10-20 15:30']);
});

it('leaves an expiry that has passed', function () {
    app(TerminateAccount::class)->handle($this->account->id, 'Moved away');

    expect($this->account->fresh()->expiry->format('Y-m-d H:i'))->toBe('2026-10-01 00:00');
});

it('cancels the unpaid invoice of the period', function () {
    $recharge = rechargeForTermination();
    $this->travelTo(Carbon::parse('2026-10-20 15:30:00'));

    app(TerminateAccount::class)->handle($this->account->id, 'Moved away', TerminateInvoice::Cancel);

    $entry = Activity::query()->where('event', 'terminated')->sole();
    expect($recharge->invoice->fresh())
        ->status->toBe(InvoiceStatus::Cancelled)
        ->cancel_reason->toBe('Terminated: Moved away')
        ->and($recharge->fresh()->amount)->toBe('0.00')
        ->and($entry->attribute_changes['attributes'])->toMatchArray(['invoice' => 'INV-1', 'invoice_choice' => 'cancel']);
});

it('charges only the days used', function () {
    $recharge = rechargeForTermination();
    $this->travelTo(Carbon::parse('2026-10-20 15:30:00'));

    app(TerminateAccount::class)->handle($this->account->id, 'Moved away', TerminateInvoice::DaysUsed);

    $new = Invoice::query()->where('number', 'INV-2')->sole();
    expect($recharge->fresh()->invoice->number)->toBe('INV-2')
        ->and($new->period_from->format('Y-m-d H:i'))->toBe('2026-10-10 14:30')
        ->and($new->period_to->format('Y-m-d H:i'))->toBe('2026-10-20 15:30')
        ->and($new->lines()->sole())
        ->unit_price->toBe('183.33')
        ->sub_description->toBe('Charges for period 10 Oct 2026 to 20 Oct 2026 (11 of 30 days)')
        ->and($new)->total->toBe('216.33')->status->toBe(InvoiceStatus::Unpaid)
        ->and(Invoice::query()->where('number', 'INV-1')->sole()->status)->toBe(InvoiceStatus::Cancelled)
        ->and($recharge->fresh()->amount)->toBe('216.33')
        ->and(Activity::query()->where('event', 'terminated')->sole()->attribute_changes['attributes'])
        ->toMatchArray(['invoice' => 'INV-1', 'invoice_choice' => 'days-used', 'new_invoice' => 'INV-2', 'new_total' => '216.33']);
});

it('offers the choice only for an unpaid invoice of a running period', function (Closure $setup, ?array $choices) {
    $setup();

    $offer = TerminationInvoice::for($this->account->fresh());

    expect($offer?->choices())->toBe($choices);
})->with([
    'unpaid, running' => [fn () => rechargeForTermination(), ['keep', 'cancel', 'days-used']],
    'partly paid' => [fn () => rechargeForTermination('100'), null],
    'paid' => [fn () => rechargeForTermination('590'), null],
    'no recharge' => [fn () => null, null],
    'period over' => [function () {
        rechargeForTermination();
        test()->travelTo(Carbon::parse('2026-11-10 00:00:00'));
    }, null],
    'cancelled recharge' => [fn () => rechargeForTermination()->update(['cancelled_at' => now()]), null],
    'under two days' => [function () {
        app(RechargeAccount::class)->handle(test()->account->id, test()->plan->id, Carbon::parse('2026-10-11 14:30'), '500', null);
    }, ['keep', 'cancel']],
]);

it('offers Keep and Cancel for a first-login validity still waiting', function () {
    turnHotspotOn();
    $account = Account::factory()->create(['service_type' => ServiceType::Hotspot, 'expiry' => null]);
    app(RechargeAccount::class)->handle($account->id, Plan::factory()->hours(3)->firstLogin()->create(['price' => 50])->id, null, '50', null);

    expect(TerminationInvoice::for($account->fresh())?->choices())->toBe(['keep', 'cancel']);

    app(TerminateAccount::class)->handle($account->id, 'Gone', TerminateInvoice::Cancel);

    expect($account->fresh()->hotspot_pending_validity)->toBeNull()
        ->and(Invoice::query()->sole()->status)->toBe(InvoiceStatus::Cancelled);
});

it('refuses a choice that is not offered and changes nothing', function () {
    $recharge = rechargeForTermination('590');

    expect(fn () => app(TerminateAccount::class)->handle($this->account->id, 'Moved away', TerminateInvoice::Cancel))
        ->toThrow(InvalidArgumentException::class);

    expect($this->account->fresh()->status_id)->toBe(AccountStatus::Active)
        ->and($recharge->invoice->fresh()->status)->toBe(InvoiceStatus::Paid);
});

it('shows the invoice choice in the Terminate dialog and applies it', function () {
    Queue::fake();
    $recharge = rechargeForTermination();
    $this->travelTo(Carbon::parse('2026-10-20 15:30:00'));

    Livewire::test('pages::customers.plan-card', ['accountId' => $this->account->id])
        ->call('openTerminate')
        ->assertSee('Unpaid invoice INV-1')
        ->assertSee('11 of 30 days')
        ->set('terminate_note', 'Moved away')
        ->set('terminate_invoice', 'cancel')
        ->call('terminate')
        ->assertHasNoErrors();

    expect($recharge->invoice->fresh()->status)->toBe(InvoiceStatus::Cancelled);
});

it('gives staff who cannot cancel invoices no invoice choice', function () {
    Queue::fake();
    $recharge = rechargeForTermination();
    $this->actingAs(staffHolding(Permission::ViewCustomers, Permission::ChangeCustomerStatus));

    Livewire::test('pages::customers.plan-card', ['accountId' => $this->account->id])
        ->call('openTerminate')
        ->assertDontSee('Unpaid invoice INV-1')
        ->set('terminate_note', 'Moved away')
        ->set('terminate_invoice', 'cancel')
        ->call('terminate')
        ->assertHasErrors('terminate_invoice')
        ->set('terminate_invoice', 'keep')
        ->call('terminate')
        ->assertHasNoErrors();

    expect($recharge->invoice->fresh()->status)->toBe(InvoiceStatus::Unpaid)
        ->and($this->account->fresh()->status_id)->toBe(AccountStatus::Terminated);
});
