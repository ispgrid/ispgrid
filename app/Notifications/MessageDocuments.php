<?php

namespace App\Notifications;

use App\Actions\Billing\IssueInvoice;
use App\Billing\BillingSettings;
use App\Billing\LineInput;
use App\Billing\Pdf\DompdfDocument;
use App\Billing\Pdf\InvoicePdf;
use App\Billing\Pdf\ReceiptPdf;
use App\Billing\Pdf\ReceiptView;
use App\Enums\InvoiceKind;
use App\Enums\InvoiceStatus;
use App\Models\Account;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\InvoiceTaxLine;
use App\Models\NotificationLog;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Notifications\Contracts\SendsFiles;
use App\Notifications\Triggers\OnlinePaymentReceived;
use App\Notifications\Triggers\PaymentRecorded;
use App\Notifications\Triggers\RechargeDone;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * The PDFs a message carries, rendered in memory at send time and never written to disk: a recharge message gets
 * its invoice, a payment message the receipt of each payment. Only for providers that send files, and only when the
 * rule's "Attach" box is on. A Send test (a row without a once-key) gets a sample made from made-up data instead.
 */
final class MessageDocuments
{
    /** @var array<string, ?Attachment> samples made in this request, by trigger */
    private static array $samples = [];

    /** Triggers whose messages can carry the invoice. */
    public const INVOICE_TRIGGERS = [RechargeDone::class];

    /** Triggers whose messages can carry receipts. */
    public const RECEIPT_TRIGGERS = [OnlinePaymentReceived::class, PaymentRecorded::class];

    /**
     * @return list<Attachment>
     */
    public static function for(NotificationLog $log): array
    {
        if (! self::attaches($log)) {
            return [];
        }

        if ($log->once_key === null) {
            $sample = self::sample((string) $log->rule?->trigger);

            return $sample === null ? [] : [$sample];
        }

        $files = [];
        $invoice = self::invoice($log);

        if ($invoice !== null) {
            $files[] = new Attachment('Invoice-'.$invoice->number.'.pdf', 'application/pdf', app(InvoicePdf::class)->render($invoice));
        }

        foreach (self::payments($log) as $payment) {
            $files[] = new Attachment('Receipt-'.ReceiptView::number($payment).'.pdf', 'application/pdf', app(ReceiptPdf::class)->render($payment));
        }

        return $files;
    }

    /**
     * Whether a document the message is about is gone (a cancelled invoice, a removed payment): the text goes alone
     * and the log says so.
     */
    public static function missing(NotificationLog $log): bool
    {
        if (! self::attaches($log)) {
            return false;
        }

        if ($log->once_key === null) {
            return self::documentFor((string) $log->rule?->trigger) !== null && self::sample((string) $log->rule?->trigger) === null;
        }

        $invoiceGone = $log->recharge?->invoice_id !== null && self::invoice($log) === null;

        return $invoiceGone || count(self::payments($log)) < count($log->payment_ids ?? []);
    }

    /**
     * Whether a rule on this trigger can attach a document, so the rule form offers the box.
     */
    public static function documentFor(string $trigger): ?string
    {
        return match (true) {
            in_array($trigger, array_map(fn (string $class): string => $class::key(), self::INVOICE_TRIGGERS), true) => 'invoice',
            in_array($trigger, array_map(fn (string $class): string => $class::key(), self::RECEIPT_TRIGGERS), true) => 'receipt',
            default => null,
        };
    }

    /**
     * A sample invoice or receipt from made-up data, for a Send test: a real customer's document never goes to a
     * typed-in test number. Null when the trigger has no document or the sample cannot be rendered.
     */
    public static function sample(string $trigger): ?Attachment
    {
        if (array_key_exists($trigger, self::$samples)) {
            return self::$samples[$trigger];
        }

        return self::$samples[$trigger] = self::makeSample($trigger);
    }

    private static function makeSample(string $trigger): ?Attachment
    {
        $document = self::documentFor($trigger);

        if ($document === null) {
            return null;
        }

        try {
            $invoice = self::sampleInvoice();

            if ($document === 'invoice') {
                return new Attachment('Invoice-INV-SAMPLE.pdf', 'application/pdf', app(InvoicePdf::class)->render($invoice));
            }

            $payment = (new Payment)->forceFill(['id' => 0, 'amount' => $invoice->total, 'paid_at' => $invoice->issue_date, 'reference' => null])
                ->setRelation('method', (new PaymentMethod)->forceFill(['name' => 'Cash']));
            $receipt = [...ReceiptView::for($payment, $invoice), 'number' => 'RCPT-SAMPLE', 'balance_after' => null];

            return new Attachment('Receipt-RCPT-SAMPLE.pdf', 'application/pdf', DompdfDocument::render(view('pdf.receipt', ['receipt' => $receipt])->render()));
        } catch (Throwable) {
            return null;
        }
    }

    private static function attaches(NotificationLog $log): bool
    {
        $rule = $log->rule;
        $class = app(NotificationRegistry::class)->providerClass($log->provider);

        return $rule !== null && $rule->attach_document && $class !== null && is_subclass_of($class, SendsFiles::class);
    }

    private static function invoice(NotificationLog $log): ?Invoice
    {
        $invoice = $log->recharge?->invoice;

        return $invoice === null || $invoice->status === InvoiceStatus::Cancelled ? null : $invoice;
    }

    /**
     * @return list<Payment>
     */
    private static function payments(NotificationLog $log): array
    {
        $ids = $log->payment_ids ?? [];

        return $ids === [] ? [] : array_values(Payment::query()->whereIn('id', $ids)->orderBy('id')->get()->all());
    }

    private static function sampleInvoice(): Invoice
    {
        $settings = BillingSettings::current();
        $account = (new Account)->forceFill(['fullname' => 'Sample Customer', 'username' => 'sample.customer', 'payment_terms_days' => 0]);
        $draft = IssueInvoice::draft($account, [new LineInput('Internet plan (sample)', null, null, '1', '500', '0', true)], false, $settings);
        $today = CarbonImmutable::today();

        $invoice = (new Invoice)->forceFill([
            ...IssueInvoice::printed($account, $draft, $settings),
            'number' => 'INV-SAMPLE',
            'kind' => InvoiceKind::Manual,
            'status' => InvoiceStatus::Unpaid,
            'issue_date' => $today,
            'due_date' => $today,
            'terms_days' => 0,
        ]);

        return $invoice
            ->setRelation('lines', (new InvoiceLine)->newCollection(array_map(fn (array $row): InvoiceLine => (new InvoiceLine)->forceFill($row), IssueInvoice::lineRows($draft))))
            ->setRelation('taxLines', (new InvoiceTaxLine)->newCollection(array_map(fn (array $row): InvoiceTaxLine => (new InvoiceTaxLine)->forceFill($row), IssueInvoice::taxRows($draft))))
            ->setRelation('replaces', null)
            ->setRelation('replacedBy', null);
    }
}
