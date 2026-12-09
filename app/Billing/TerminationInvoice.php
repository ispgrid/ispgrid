<?php

namespace App\Billing;

use App\Actions\Billing\IssueInvoice;
use App\Enums\InvoiceStatus;
use App\Enums\TerminateInvoice;
use App\Models\Account;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\Recharge;
use App\Support\Currency;
use Carbon\CarbonInterface;

/**
 * The unpaid invoice Terminate may cancel or cut down to the days used: the invoice of the customer's latest recharge
 * (not cancelled) while nothing is paid on it and its bill period runs now, or its first-login validity still waits.
 * Days are whole days: used rounds up (at least 1), the period rounds to the nearest day. Charging the days used
 * needs a period of 2 days or more that is not used up.
 */
final readonly class TerminationInvoice
{
    private function __construct(
        public Invoice $invoice,
        public Recharge $recharge,
        public ?int $usedDays,
        public ?int $totalDays,
    ) {}

    public static function for(Account $account, ?CarbonInterface $now = null): ?self
    {
        $now ??= now();
        $recharge = Recharge::query()->where('account_id', $account->id)->latest('id')->first();

        if ($recharge === null || $recharge->cancelled_at !== null || $recharge->invoice_id === null) {
            return null;
        }

        $invoice = Invoice::query()->find($recharge->invoice_id);

        if ($invoice === null || $invoice->status !== InvoiceStatus::Unpaid || $invoice->payments()->exists() || $invoice->refunds()->exists()) {
            return null;
        }

        if ($invoice->period_from === null || $invoice->period_to === null) {
            return $account->hotspot_pending_validity !== null ? new self($invoice, $recharge, null, null) : null;
        }

        if ($invoice->period_from->greaterThan($now) || $invoice->period_to->lessThanOrEqualTo($now)) {
            return null;
        }

        $used = max(1, (int) ceil($invoice->period_from->diffInSeconds($now) / 86400));
        $total = (int) round($invoice->period_from->diffInSeconds($invoice->period_to) / 86400);

        return new self($invoice, $recharge, $used, $total);
    }

    /**
     * The choices staff get, as TerminateInvoice values.
     *
     * @return list<string>
     */
    public function choices(): array
    {
        return array_map(fn (TerminateInvoice $choice): string => $choice->value, array_values(array_filter(
            TerminateInvoice::cases(),
            fn (TerminateInvoice $choice): bool => $choice !== TerminateInvoice::DaysUsed || $this->chargesDaysUsed(),
        )));
    }

    public function chargesDaysUsed(): bool
    {
        return $this->totalDays !== null && $this->totalDays >= 2 && $this->usedDays < $this->totalDays;
    }

    /**
     * The invoice's lines at their price times used / total days, the bill period ending now.
     *
     * @return list<LineInput>
     */
    public function daysUsedLines(CarbonInterface $now): array
    {
        $decimals = Currency::decimals();
        $scale = fn (string $amount): string => Decimal::round(Decimal::div(Decimal::mul($amount, (string) $this->usedDays), (string) $this->totalDays, 6), $decimals);
        $period = 'Charges for period '.$this->invoice->period_from->format(RechargeInvoice::DATE_FORMAT).' to '.$now->format(RechargeInvoice::DATE_FORMAT)
            ." ({$this->usedDays} of {$this->totalDays} days)";

        return $this->invoice->lines->map(fn (InvoiceLine $line): LineInput => new LineInput(
            description: $line->description,
            subDescription: str_starts_with((string) $line->sub_description, 'Charges for period ') ? $period : $line->sub_description,
            itemCode: $line->item_code,
            quantity: (string) $line->quantity,
            unitPrice: $scale((string) $line->unit_price),
            discountPercent: (string) $line->discount_percent,
            taxed: (bool) $line->taxed,
            discountAmount: Decimal::compare((string) $line->discount_amount, '0') > 0 && Decimal::compare((string) $line->discount_percent, '0') === 0
                ? $scale((string) $line->discount_amount) : null,
            itemId: $line->item_id,
        ))->values()->all();
    }

    public function roundOff(): bool
    {
        return Decimal::compare((string) $this->invoice->round_off, '0') !== 0 || (bool) $this->recharge->plan?->round_off;
    }

    /**
     * The total the invoice would have for the days used.
     */
    public function daysUsedTotal(Account $account, CarbonInterface $now): string
    {
        return IssueInvoice::draft($account, $this->daysUsedLines($now), $this->roundOff(), BillingSettings::current())->total;
    }
}
