<?php

namespace App\Livewire\Concerns;

use App\Actions\Billing\CancelInvoice;
use App\Actions\Billing\RecordPayment;
use App\Actions\Billing\RemovePayment;
use App\Actions\Customers\CancelRecharge;
use App\Billing\BillingSettings;
use App\Billing\Pdf\ReceiptView;
use App\Billing\Statement;
use App\Enums\DisconnectReason;
use App\Enums\ValidityUnit;
use App\Exceptions\CannotCancelRecharge;
use App\Exceptions\InvoiceHasPayments;
use App\Exceptions\PaymentExceedsBalance;
use App\Jobs\DisconnectAccount;
use App\Models\Account;
use App\Models\AppSetting;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Recharge;
use App\Notifications\Notifier;
use App\Notifications\PaymentNotice;
use App\Notifications\Triggers\PaymentRecorded;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;

/**
 * Record payment, Remove payment and Cancel invoice on one customer's invoices (the Billing tab and the invoice
 * page; their dialogs are in partials/invoice-dialogs). Needs TakesPayment and an $accountId; the component says
 * what happens after a change in invoiceChanged(). Nothing changes on a deleted customer. While invoicing is off no
 * new payment is taken, but Remove payment and Cancel invoice still fix mistakes (and free a waiting advance renewal).
 * Cancelling the invoice of the customer's latest recharge cancels the recharge too (CancelRecharge), so the expiry and
 * plan go back; that needs Cancel recharges.
 */
trait ManagesInvoices
{
    /**
     * The invoice a payment is being recorded for, the payment being removed and the invoice being cancelled.
     */
    #[Locked]
    public ?int $paying_invoice_id = null;

    #[Locked]
    public ?int $removing_payment_id = null;

    #[Locked]
    public ?int $cancelling_invoice_id = null;

    public string $remove_reason = '';

    public string $cancel_reason = '';

    /**
     * After an invoice or payment changed: close the dialog, refresh what the page shows and say so.
     */
    abstract protected function invoiceChanged(string $dialog, string $message): void;

    /**
     * The balance of the invoice a payment is being recorded for.
     */
    #[Computed]
    public function payingBalance(): string
    {
        return $this->paying_invoice_id === null ? '0' : (string) $this->ownInvoice($this->paying_invoice_id)->balance;
    }

    public function openRecordPayment(int $invoiceId): void
    {
        $this->authorizeLive('record-payments');
        abort_unless(BillingSettings::current()->enabled, 403);
        $invoice = $this->ownInvoice($invoiceId);
        $this->resetValidation();
        $this->paying_invoice_id = $invoice->id;
        unset($this->payingBalance);
        $this->resetPayment();
        $this->dispatch('modal-open', name: 'billing-record-payment');
    }

    public function recordPayment(RecordPayment $record): void
    {
        $this->authorizeLive('record-payments');
        abort_unless(BillingSettings::current()->enabled, 403);
        abort_if($this->paying_invoice_id === null, 404);
        $balance = $this->payingBalance;
        $this->paid_now = true;

        $this->validate($this->paymentRules($balance), [], $this->paymentAttributes());
        $payment = $this->paymentInput($balance);

        if ($payment === null) {
            $this->invoiceChanged('billing-record-payment', __('Nothing is due on this invoice.'));

            return;
        }

        try {
            $recorded = $record->handle($this->paying_invoice_id, $payment);
        } catch (PaymentExceedsBalance) {
            unset($this->payingBalance);
            $this->addError('payment_amount', __('The payment must be more than 0 and at most the total.'));

            return;
        }

        unset($this->payingBalance);
        $this->notifyPaymentRecorded($recorded);
        $this->invoiceChanged('billing-record-payment', __('Payment recorded.'));
    }

    /**
     * The customer's message for a payment staff recorded (rules on Payment recorded).
     */
    private function notifyPaymentRecorded(Payment $payment): void
    {
        $payment->loadMissing('invoice', 'method');
        $account = Account::withTrashed()->findOrFail($payment->account_id);

        app(Notifier::class)->fire(PaymentRecorded::key(), $account, null, new PaymentNotice(
            'payment-'.$payment->id,
            (string) $payment->amount,
            ReceiptView::number($payment),
            (string) $payment->invoice?->number,
            (string) $payment->method?->name,
            Statement::dues($account),
        ), paymentIds: [$payment->id]);
    }

    public function openRemovePayment(int $paymentId): void
    {
        $this->authorizeLive('record-payments');
        $this->resetValidation();
        $this->removing_payment_id = Payment::query()->where('account_id', $this->accountId)->findOrFail($paymentId)->id;
        $this->remove_reason = '';
        $this->dispatch('modal-open', name: 'billing-remove-payment');
    }

    public function removePayment(RemovePayment $remove): void
    {
        $this->authorizeLive('record-payments');
        abort_if($this->removing_payment_id === null, 404);
        $this->remove_reason = trim($this->remove_reason);
        $this->validate(['remove_reason' => ['required', 'string', 'max:255']], [], ['remove_reason' => __('reason')]);

        $remove->handle(Payment::query()->where('account_id', $this->accountId)->findOrFail($this->removing_payment_id)->id, $this->remove_reason);
        $this->invoiceChanged('billing-remove-payment', __('Payment removed.'));
    }

    public function openCancelInvoice(int $invoiceId): void
    {
        $this->authorizeLive('cancel-invoices');
        $this->resetValidation();
        $this->cancelling_invoice_id = $this->ownInvoice($invoiceId)->id;
        $this->cancel_reason = '';
        unset($this->cancellingRecharge);
        $this->dispatch('modal-open', name: 'billing-cancel-invoice');
    }

    /**
     * What cancelling the open invoice does to its recharge: 'recharge' (it is the latest recharge's, which is
     * cancelled too), 'refused' (the same, for staff without Cancel recharges) or 'older' (an earlier recharge's: the
     * expiry stays); null for an invoice without a recharge.
     *
     * @return ?array{mode: string, text: string}
     */
    #[Computed]
    public function cancellingRecharge(): ?array
    {
        $recharge = $this->cancelling_invoice_id === null ? null
            : Recharge::query()->where('invoice_id', $this->cancelling_invoice_id)->with('oldPlan')->latest('id')->first();

        if ($recharge === null) {
            return null;
        }

        if (! CancelRecharge::cancellable($recharge)) {
            return ['mode' => 'older', 'text' => __("The customer's expiry does not change.")];
        }

        if (! Gate::allows('cancel-recharges')) {
            return ['mode' => 'refused', 'text' => __('This invoice belongs to the latest recharge. Ask someone who can cancel recharges.')];
        }

        $expiry = $recharge->old_pending_validity !== null ? ValidityUnit::firstLoginLabel($recharge->old_pending_validity)
            : ($recharge->old_expiry?->format(AppSetting::valueOf('date_format', 'd/m/Y').' H:i') ?? __('none'));

        return ['mode' => 'recharge', 'text' => __('This also cancels the recharge: the expiry and plan go back to :expiry, :plan.', [
            'expiry' => $expiry, 'plan' => $recharge->oldPlan?->name ?? __('no plan'),
        ])];
    }

    public function cancelInvoice(CancelInvoice $cancel): void
    {
        $this->authorizeLive('cancel-invoices');
        abort_if($this->cancelling_invoice_id === null, 404);
        $this->cancel_reason = trim($this->cancel_reason);
        $this->validate(['cancel_reason' => ['required', 'string', 'max:255']], [], ['cancel_reason' => __('reason')]);
        unset($this->cancellingRecharge);
        $mode = $this->cancellingRecharge['mode'] ?? null;

        if ($mode === 'refused') {
            $this->addError('cancel_reason', __('This invoice belongs to the latest recharge. Ask someone who can cancel recharges.'));

            return;
        }

        if ($mode === 'recharge') {
            $this->cancelLatestRecharge();

            return;
        }

        try {
            $cancel->handle($this->ownInvoice($this->cancelling_invoice_id)->id, $this->cancel_reason);
        } catch (InvoiceHasPayments) {
            $this->addError('cancel_reason', __('This invoice has payments. Remove them first.'));

            return;
        }

        $this->invoiceChanged('billing-cancel-invoice', __('Invoice cancelled.'));
    }

    /**
     * Cancel invoice on the latest recharge's invoice: the recharge is undone with it (CancelRecharge), and an online
     * customer is disconnected when that changes their plan or expiry.
     */
    private function cancelLatestRecharge(): void
    {
        $invoice = $this->ownInvoice((int) $this->cancelling_invoice_id);
        $recharge = Recharge::query()->where('invoice_id', $invoice->id)->latest('id')->firstOrFail();

        try {
            $disconnect = app(CancelRecharge::class)->handle($recharge->id, $this->cancel_reason);
        } catch (CannotCancelRecharge $refused) {
            unset($this->cancellingRecharge);
            $this->addError('cancel_reason', match ($refused->why) {
                'payments' => __('Remove its payments first, or use Correct recharge.'),
                'advance-waiting' => __('Cancel the advance renewal first.'),
                'plan-deleted' => __('The plan before this recharge was deleted. Use Change plan and Change expiry instead.'),
                default => __('Only the latest recharge can be cancelled.'),
            });

            return;
        }

        $account = Account::withTrashed()->findOrFail($invoice->account_id);
        $disconnected = $disconnect && DisconnectAccount::dispatchIfOnline($account->username, DisconnectReason::RechargeCancelled);
        $this->invoiceChanged('billing-cancel-invoice', $disconnected
            ? __('Invoice and recharge cancelled. They are disconnected so the change applies now.')
            : __('Invoice and recharge cancelled.'));
    }

    /**
     * The action's permission, and a customer that is not deleted.
     */
    protected function authorizeLive(string $ability): void
    {
        $this->authorize($ability);
        abort_if(Account::onlyTrashed()->whereKey($this->accountId)->exists(), 403);
    }

    /**
     * One of this customer's invoices (404 for anyone else's).
     */
    protected function ownInvoice(int $invoiceId): Invoice
    {
        return Invoice::query()->where('account_id', $this->accountId)->findOrFail($invoiceId);
    }
}
