<?php

namespace App\Actions\Billing;

use App\Billing\AmountInWords;
use App\Billing\BillingSettings;
use App\Billing\CustomerSnapshot;
use App\Billing\InvoiceCalculator;
use App\Billing\InvoiceDraft;
use App\Billing\InvoiceNumbers;
use App\Billing\LineInput;
use App\Billing\PaymentInput;
use App\Billing\Tax\TaxContext;
use App\Enums\InvoiceKind;
use App\Enums\InvoiceStatus;
use App\Exceptions\InvoicingNotReady;
use App\Models\Account;
use App\Models\AppSetting;
use App\Models\Invoice;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Issues an invoice: works out its amounts from the lines with the customer's own place of supply, takes the next
 * number of the issue date's series, copies the company, the customer and the amounts into it, and records the
 * payment taken at the same time. It joins the caller's transaction, so a recharge and its invoice are saved
 * together or not at all.
 */
final class IssueInvoice
{
    public function __construct(private readonly RecordPayment $recordPayment) {}

    /**
     * The amounts an invoice for these lines would have, as the recharge dialogs show them before issuing.
     *
     * @param  list<LineInput>  $lines
     */
    public static function draft(Account $account, array $lines, bool $roundOff, BillingSettings $settings): InvoiceDraft
    {
        $context = new TaxContext(CustomerSnapshot::of($account, $settings)['place_of_supply']);

        return (new InvoiceCalculator)->calculate($lines, $settings->tax(), $settings->taxConfig, $context, $settings->pricesIncludeTax, $roundOff, $settings->decimals);
    }

    /**
     * @param  list<LineInput>  $lines
     */
    public function handle(
        Account $account,
        array $lines,
        bool $roundOff,
        InvoiceKind $kind,
        CarbonInterface $issueDate,
        ?PaymentInput $payment = null,
        ?CarbonInterface $periodFrom = null,
        ?CarbonInterface $periodTo = null,
        ?string $validityText = null,
        ?int $rechargeId = null,
        ?Invoice $replaces = null,
        ?int $customerServiceId = null,
    ): Invoice {
        $settings = BillingSettings::current();

        if (! $settings->canIssue()) {
            throw new InvoicingNotReady('Invoicing is off or the company details are not filled in.');
        }

        $draft = self::draft($account, $lines, $roundOff, $settings);

        return DB::transaction(function () use ($settings, $account, $draft, $kind, $issueDate, $payment, $periodFrom, $periodTo, $validityText, $rechargeId, $replaces, $customerServiceId): Invoice {
            $number = (new InvoiceNumbers($settings))->next($issueDate);

            $invoice = Invoice::query()->create([
                ...self::printed($account, $draft, $settings),
                'number' => $number['number'],
                'series' => $number['series'],
                'sequence' => $number['sequence'],
                'account_id' => $account->id,
                'recharge_id' => $rechargeId,
                'customer_service_id' => $customerServiceId,
                'replaces_invoice_id' => $replaces?->id,
                'kind' => $kind,
                'status' => InvoiceStatus::Unpaid,
                'issue_date' => $issueDate,
                'due_date' => $issueDate->copy()->addDays($account->payment_terms_days),
                'terms_days' => $account->payment_terms_days,
                'period_from' => $periodFrom,
                'period_to' => $periodTo,
                'validity_text' => $validityText,
                'user_id' => auth()->id(),
            ]);

            $invoice->lines()->createMany(self::lineRows($draft));
            $invoice->taxLines()->createMany(self::taxRows($draft));

            $invoice->refreshStatus();

            activity()
                ->performedOn($account)
                ->event('invoice-issued')
                ->withChanges(['old' => [], 'attributes' => array_filter(['invoice' => $invoice->number, 'total' => $invoice->total, 'replaces' => $replaces?->number])])
                ->log('invoice-issued');

            if ($payment !== null) {
                $this->recordPayment->handle($invoice->id, $payment);
            }

            return $invoice->refresh();
        }, attempts: 3);
    }

    /**
     * What an invoice prints that is copied in at issue: the title, the company and customer, the tax setup and the
     * amounts. Also used for the sample invoice a Send test attaches.
     *
     * @return array<string, mixed>
     */
    public static function printed(Account $account, InvoiceDraft $draft, BillingSettings $settings): array
    {
        $customer = CustomerSnapshot::of($account, $settings);
        $setup = $settings->tax();
        $grouping = (string) AppSetting::valueOf('number_grouping', 'international');

        return [
            'title' => $settings->invoiceTitle(),
            'period_label' => $settings->periodLabel !== '' ? $settings->periodLabel : null,
            'place_of_supply' => $customer['place_of_supply'],
            'tax_setup' => $setup->id(),
            'item_code_label' => $setup->itemCodeLabel(),
            'company' => array_merge($settings->company->toArray(), [
                'logo' => $settings->logo,
                'currency' => [
                    'code' => $settings->currencyCode,
                    'symbol' => (string) AppSetting::valueOf('currency_symbol', ''),
                    'decimals' => $settings->decimals,
                    'grouping' => $grouping,
                ],
            ]),
            'customer' => $customer,
            'taxable_total' => $draft->taxableTotal,
            'tax_total' => $draft->taxTotal,
            'round_off' => $draft->roundOff,
            'total' => $draft->total,
            'paid_total' => '0',
            'balance' => $draft->total,
            'total_in_words' => AmountInWords::format($draft->total, $settings->currencyCode, $grouping === 'indian', $settings->decimals),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function lineRows(InvoiceDraft $draft): array
    {
        $rows = [];

        foreach ($draft->lines as $position => $line) {
            $rows[] = [
                'position' => $position + 1,
                'item_id' => $line->input->itemId,
                'description' => $line->input->description,
                'sub_description' => $line->input->subDescription,
                'item_code' => $line->input->itemCode,
                'quantity' => $line->input->quantity,
                'unit_price' => $line->input->unitPrice,
                'discount_percent' => $line->input->discountAmount === null ? $line->input->discountPercent : '0',
                'discount_amount' => $line->discountAmount,
                'taxable' => $line->taxable,
                'taxed' => $line->input->taxed,
            ];
        }

        return $rows;
    }

    /**
     * @return list<array{position: int, name: string, rate: string, amount: string}>
     */
    public static function taxRows(InvoiceDraft $draft): array
    {
        $rows = [];

        foreach ($draft->taxLines as $position => $taxLine) {
            $rows[] = ['position' => $position + 1, 'name' => $taxLine->name, 'rate' => $taxLine->rate, 'amount' => $taxLine->amount];
        }

        return $rows;
    }
}
