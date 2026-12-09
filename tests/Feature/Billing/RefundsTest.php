<?php

use App\Actions\Billing\IssueInvoice;
use App\Billing\PaymentInput;
use App\Billing\Statement;
use App\Enums\InvoiceKind;
use App\Enums\InvoiceStatus;
use App\Enums\Permission;
use App\Models\Account;
use App\Models\Invoice;
use App\Models\PaymentMethod;
use App\Models\Refund;
use App\Support\Dashboard\MoneyFigures;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-10-21 10:00:00'));
    $this->boss = staffHolding(...Permission::cases());
    $this->actingAs($this->boss);
    turnInvoicingOn();
    $this->account = Account::factory()->create(['username' => 'alice']);
});

function refundedInvoice(string $price, string $paid, string $refund, string $method = 'Cash', string $refundMethod = 'Cash'): Invoice
{
    $invoice = app(IssueInvoice::class)->handle(test()->account, billingLines($price), false, InvoiceKind::Manual, now(),
        new PaymentInput(PaymentMethod::query()->where('name', $method)->sole()->id, $paid, null, now(), null));
    Refund::factory()->create([
        'invoice_id' => $invoice->id,
        'payment_method_id' => PaymentMethod::query()->where('name', $refundMethod)->sole()->id,
        'amount' => $refund,
        'reference' => 'R-1',
    ]);
    $invoice->refreshStatus();

    return $invoice->fresh();
}

it('counts paid as payments less refunds', function () {
    $invoice = refundedInvoice('500', '590', '100');

    expect($invoice)
        ->paid_total->toBe('490.00')
        ->balance->toBe('100.00')
        ->status->toBe(InvoiceStatus::PartlyPaid);
});

it('shows a refund as a debit in the statement', function () {
    refundedInvoice('500', '590', '100');

    $rows = Statement::for($this->account);

    expect(array_column($rows, 'text'))->toBe(['Invoice INV-1', 'Payment for INV-1, Cash', 'Refund for INV-1, Cash'])
        ->and($rows[2]['debit'])->toBe('100.00')
        ->and($rows[2]['balance'])->toBe('100.00')
        ->and(Statement::dues($this->account))->toBe('100.00');
});

it('takes refunds off the money collected', function () {
    refundedInvoice('500', '590', '100', 'UPI', 'UPI');
    refundedInvoice('100', '118', '18');

    $cards = collect(MoneyFigures::cards($this->boss))->keyBy('label');

    expect($cards['Collected today']['value'])->toBe('590.00')
        ->and($cards['Collected this month']['value'])->toBe('590.00')
        ->and($cards['Collected this month']['hint'])->toBe('Cash 100.00, UPI 490.00');
});

it('lists refunds on the Payments page and nets the totals', function () {
    refundedInvoice('500', '590', '100', 'UPI', 'UPI');

    $page = Livewire::test('pages::payments.index')
        ->assertSee('Refunds')
        ->assertSee('R-1');

    expect($page->instance()->methodTotals)->toBe(['UPI' => '490.00']);
});

it('lists refunds on the invoice page', function () {
    $invoice = refundedInvoice('500', '590', '100');

    Livewire::test('pages::invoices.show', ['invoice' => $invoice->id])
        ->assertSee('Refund')
        ->assertSee('R-1');
});
