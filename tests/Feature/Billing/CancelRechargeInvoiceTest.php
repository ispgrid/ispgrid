<?php

use App\Actions\Customers\RechargeAccount;
use App\Billing\ChargeOptions;
use App\Billing\PaymentInput;
use App\Enums\AccountStatus;
use App\Enums\InvoiceStatus;
use App\Enums\Permission;
use App\Models\Account;
use App\Models\PaymentMethod;
use App\Models\Plan;
use App\Models\Recharge;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-10 14:30:00'));
    turnInvoicingOn();
    $this->old = Plan::factory()->create(['slug' => 'home', 'name' => 'Home 25', 'price' => 500]);
    $this->wrong = Plan::factory()->create(['slug' => 'fiber', 'name' => 'Fiber 100', 'price' => 900]);
    $this->account = Account::factory()->create([
        'username' => 'alice', 'plan_id' => $this->old->id, 'expiry' => '2026-10-20 00:00:00', 'status_id' => AccountStatus::Active,
    ]);
    $this->actingAs(staffHolding(...Permission::cases()));
});

function rechargeInvoiced(Plan $plan, string $expiry, ?string $paid = null): Recharge
{
    $payment = $paid === null ? null : new PaymentInput(PaymentMethod::query()->where('name', 'Cash')->sole()->id, $paid, null, now(), null);

    return app(RechargeAccount::class)->handle(test()->account->id, $plan->id, Carbon::parse($expiry), (string) $plan->price, null,
        charge: new ChargeOptions(payment: $payment));
}

it('cancels the latest recharge with its invoice, so the expiry and plan go back', function () {
    $recharge = rechargeInvoiced($this->wrong, '2026-11-19 00:00');

    Livewire::test('pages::invoices.show', ['invoice' => $recharge->invoice_id])
        ->call('openCancelInvoice', $recharge->invoice_id)
        ->assertSee('This also cancels the recharge')
        ->set('cancel_reason', 'Wrong plan')
        ->call('cancelInvoice')
        ->assertHasNoErrors();

    expect($this->account->fresh())
        ->expiry->format('Y-m-d H:i')->toBe('2026-10-20 00:00')
        ->plan_id->toBe($this->old->id)
        ->and($recharge->fresh()->cancelled_at)->not->toBeNull()
        ->and($recharge->invoice->fresh()->status)->toBe(InvoiceStatus::Cancelled);
});

it('refuses staff without Cancel recharges', function () {
    $recharge = rechargeInvoiced($this->wrong, '2026-11-19 00:00');
    $this->actingAs(staffHolding(Permission::ViewCustomers, Permission::ViewInvoices, Permission::CancelInvoices));

    Livewire::test('pages::invoices.show', ['invoice' => $recharge->invoice_id])
        ->call('openCancelInvoice', $recharge->invoice_id)
        ->assertSee('This invoice belongs to the latest recharge. Ask someone who can cancel recharges.')
        ->set('cancel_reason', 'Wrong plan')
        ->call('cancelInvoice')
        ->assertHasErrors('cancel_reason');

    expect($recharge->invoice->fresh()->status)->toBe(InvoiceStatus::Unpaid)
        ->and($recharge->fresh()->cancelled_at)->toBeNull();
});

it('points to Correct recharge when the invoice has payments', function () {
    $recharge = rechargeInvoiced($this->wrong, '2026-11-19 00:00', '100');

    Livewire::test('pages::invoices.show', ['invoice' => $recharge->invoice_id])
        ->call('openCancelInvoice', $recharge->invoice_id)
        ->set('cancel_reason', 'Wrong plan')
        ->call('cancelInvoice')
        ->assertHasErrors('cancel_reason')
        ->assertSee('Remove its payments first, or use Correct recharge.');
});

it('cancels an older recharge\'s invoice as before, leaving the expiry', function () {
    $older = rechargeInvoiced($this->old, '2026-11-19 00:00');
    rechargeInvoiced($this->old, '2026-12-19 00:00');

    Livewire::test('pages::invoices.show', ['invoice' => $older->invoice_id])
        ->call('openCancelInvoice', $older->invoice_id)
        ->assertSee('The customer\'s expiry does not change.')
        ->set('cancel_reason', 'Billed twice')
        ->call('cancelInvoice')
        ->assertHasNoErrors();

    expect($older->invoice->fresh()->status)->toBe(InvoiceStatus::Cancelled)
        ->and($older->fresh()->cancelled_at)->toBeNull()
        ->and($this->account->fresh()->expiry->format('Y-m-d H:i'))->toBe('2026-12-19 00:00');
});
