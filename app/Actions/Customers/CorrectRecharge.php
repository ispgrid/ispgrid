<?php

namespace App\Actions\Customers;

use App\Actions\Billing\CancelInvoice;
use App\Actions\Billing\IssueInvoice;
use App\Actions\Radius\SyncAccountToRadius;
use App\Billing\BillingSettings;
use App\Billing\Decimal;
use App\Billing\Discount;
use App\Billing\RechargeInvoice;
use App\Billing\RefundInput;
use App\Enums\InvoiceKind;
use App\Enums\InvoiceStatus;
use App\Enums\RechargeKind;
use App\Enums\ServiceType;
use App\Enums\ValidityUnit;
use App\Exceptions\CannotCorrectRecharge;
use App\Exceptions\ExpiryChangedMeanwhile;
use App\Exceptions\FirstLoginPlanNeedsHotspot;
use App\Models\Account;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\Plan;
use App\Models\Recharge;
use App\Models\Refund;
use App\Support\Currency;
use App\Support\ExpiryCalculator;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * Corrects the customer's latest recharge when the wrong plan (or discount) was given: the right plan from the wrong
 * recharge's own start (the first one's, for a correction of a correction), so the days already used are not given
 * for free. The wrong row is marked cancelled and a new row of the same kind takes its place (corrects_id). Its
 * invoice is cancelled and reissued for the right plan, and the payments on it move to the new one; when they come to
 * more than the new total, staff return the difference and it is recorded as a refund. The usage period is not
 * restarted and no message is sent. The FreeRADIUS rows are rebuilt; the caller disconnects an online customer after
 * the commit when this returns true.
 */
final class CorrectRecharge
{
    public function __construct(private SyncAccountToRadius $sync, private IssueInvoice $issueInvoice, private CancelInvoice $cancelInvoice) {}

    /**
     * What a correction to this plan would give: the start, the new expiry (or the validity waiting for the first
     * login), the new amount, what is paid already, and the refund due or the amount still owed.
     *
     * @param  ?Discount  $discount  null: the customer's saved discount
     * @return array{start: CarbonImmutable, expiry: ?CarbonImmutable, pending: ?int, amount: string, invoiced: bool, paid: string, refund: string, owed: string, periodFrom: ?CarbonInterface}
     */
    public static function outcome(Recharge $wrong, Account $account, Plan $plan, ?Discount $discount): array
    {
        $first = self::first($wrong);
        $start = CarbonImmutable::instance($first->created_at);
        $pending = $plan->hotspot_starts_at_first_login && $account->service_type === ServiceType::Hotspot
            && ($wrong->old_expiry === null || $wrong->old_expiry->lessThanOrEqualTo($start))
            ? ($wrong->old_pending_validity ?? 0) + $plan->validityMinutes() : null;
        $expiry = $pending !== null ? null : ExpiryCalculator::fromSettings()->next(
            $first->kind === RechargeKind::ChangePlan ? null : $wrong->old_expiry, $plan->validity, $plan->validity_unit, $start);
        $decimals = Currency::decimals();
        $invoice = $wrong->invoice_id === null ? null : Invoice::query()->find($wrong->invoice_id);
        $invoiced = $invoice !== null && $invoice->status !== InvoiceStatus::Cancelled;
        $periodFrom = $pending !== null ? null : ($invoice?->period_from ?? $start);

        if ($invoiced) {
            $amount = RechargeInvoice::draft($account, $plan, BillingSettings::current(), $discount, $periodFrom, $expiry, $pending)->total;
            $paid = Decimal::round(Decimal::sub((string) $invoice->payments()->sum('amount'), (string) $invoice->refunds()->sum('amount')), $decimals);
        } else {
            $price = Decimal::round((string) $plan->price, $decimals);
            $discount ??= Discount::forAccount($account);
            $amount = $account->billing_free ? Decimal::round('0', $decimals)
                : Decimal::round(Decimal::sub($price, $discount->takenOff($price, $decimals)), $decimals);
            $paid = Decimal::round('0', $decimals);
        }

        $difference = Decimal::sub($paid, $amount);

        return [
            'start' => $start,
            'expiry' => $expiry,
            'pending' => $pending,
            'amount' => $amount,
            'invoiced' => $invoiced,
            'paid' => $paid,
            'refund' => Decimal::round(Decimal::compare($difference, '0') > 0 ? $difference : '0', $decimals),
            'owed' => Decimal::round(Decimal::compare($difference, '0') < 0 ? Decimal::sub('0', $difference) : '0', $decimals),
            'periodFrom' => $periodFrom,
        ];
    }

    /**
     * @param  ?Discount  $discount  null: the customer's saved discount
     * @param  string  $expectedExpiry  RechargeAccount::expiryKey() of the customer when the dialog was opened
     * @param  ?RefundInput  $refund  the money returned, needed when the payments exceed the new total
     * @return bool whether to disconnect: the plan changed or the new expiry has passed
     *
     * @throws CannotCorrectRecharge
     * @throws ExpiryChangedMeanwhile when the customer's expiry changed since the dialog was opened
     * @throws FirstLoginPlanNeedsHotspot when a first-login plan is chosen for a PPPoE or IPoE customer
     * @throws ModelNotFoundException when the recharge, the customer or the plan is gone
     */
    public function handle(int $rechargeId, int $planId, ?Discount $discount, string $reason, string $expectedExpiry, ?RefundInput $refund = null): bool
    {
        $reason = trim($reason);

        return DB::transaction(function () use ($rechargeId, $planId, $discount, $reason, $expectedExpiry, $refund): bool {
            // The account is locked before the row, the order RechargeAccount and CancelRecharge use.
            $accountId = (int) Recharge::query()->whereKey($rechargeId)->valueOrFail('account_id');
            $account = Account::query()->with('plan')->lockForUpdate()->findOrFail($accountId);
            $wrong = Recharge::query()->with('plan')->lockForUpdate()->findOrFail($rechargeId);

            if (! CancelRecharge::cancellable($wrong)) {
                throw new CannotCorrectRecharge($wrong->old_status === null && $wrong->cancelled_at === null ? 'too-old' : 'not-latest');
            }

            if ($account->waitingRenewal()->exists()) {
                throw new CannotCorrectRecharge('advance-waiting');
            }

            if (RechargeAccount::expiryKey($account) !== $expectedExpiry) {
                throw new ExpiryChangedMeanwhile;
            }

            if ($wrong->new_pending_validity !== null && $account->hotspot_pending_validity === null) {
                throw new CannotCorrectRecharge('first-login-started');
            }

            // Shared lock: a delete of this plan waits for the commit and then counts this customer.
            $plan = Plan::query()->sharedLock()->findOrFail($planId);

            if ($plan->hotspot_starts_at_first_login && $account->service_type !== ServiceType::Hotspot) {
                throw new FirstLoginPlanNeedsHotspot;
            }

            $outcome = self::outcome($wrong, $account, $plan, $discount);

            if (Decimal::compare($outcome['refund'], '0') > 0 && $refund === null) {
                throw new CannotCorrectRecharge('refund-needed');
            }

            if ($refund !== null && Decimal::compare($outcome['refund'], $refund->amount) !== 0) {
                throw new CannotCorrectRecharge('refund-changed');
            }

            $before = ['plan' => $account->plan?->name, 'expiry' => self::expiryText($account->expiry, $account->hotspot_pending_validity), 'amount' => (string) $wrong->amount];
            $oldPlanId = $account->plan_id;

            $account->disableLogging();
            $account->update([
                'plan_id' => $plan->id,
                'expiry' => $outcome['expiry'],
                'hotspot_pending_validity' => $outcome['pending'],
                ...($outcome['pending'] === null ? [] : ['hotspot_first_login_at' => null]),
            ]);
            $this->sync->handle($account);

            $wrong->update(['cancelled_at' => now(), 'cancelled_by' => auth()->id(), 'cancel_reason' => "Corrected: {$reason}"]);
            $new = Recharge::query()->create([
                'account_id' => $account->id,
                'plan_id' => $plan->id,
                'old_plan_id' => $wrong->old_plan_id,
                'kind' => $wrong->kind,
                'old_expiry' => $wrong->old_expiry,
                'new_expiry' => $outcome['expiry'],
                'new_pending_validity' => $outcome['pending'],
                'old_pending_validity' => $wrong->old_pending_validity,
                'old_status' => $wrong->old_status,
                'amount' => $outcome['amount'],
                'note' => $wrong->note,
                'user_id' => auth()->id(),
                'corrects_id' => $wrong->id,
            ]);

            $money = $outcome['invoiced'] ? $this->reissue($wrong, $new, $account, $plan, $discount, $outcome, $reason, $refund) : [];

            activity()
                ->performedOn($account)
                ->event('recharge-corrected')
                ->withChanges([
                    'old' => $before,
                    'attributes' => [
                        'plan' => $plan->name,
                        'expiry' => self::expiryText($outcome['expiry'], $outcome['pending']),
                        'amount' => (string) $new->fresh()?->amount,
                        'reason' => $reason,
                        ...$money,
                    ],
                ])
                ->log('recharge-corrected');

            return $plan->id !== $oldPlanId || ($outcome['expiry'] !== null && $outcome['expiry']->lessThanOrEqualTo(now()));
        }, attempts: 3);
    }

    /**
     * The new invoice for the right plan, the payments (and earlier refunds) moved onto it, the old one cancelled as
     * replaced, and the refund recorded.
     *
     * @param  array{start: CarbonImmutable, expiry: ?CarbonImmutable, pending: ?int, amount: string, invoiced: bool, paid: string, refund: string, owed: string, periodFrom: ?CarbonInterface}  $outcome
     * @return array<string, string> what the activity entry says about the money
     */
    private function reissue(Recharge $wrong, Recharge $new, Account $account, Plan $plan, ?Discount $discount, array $outcome, string $reason, ?RefundInput $refund): array
    {
        $old = Invoice::query()->lockForUpdate()->findOrFail($wrong->invoice_id);
        $settings = BillingSettings::current();
        $invoice = $this->issueInvoice->handle(
            $account, RechargeInvoice::lines($account, $plan, $settings, $discount, $outcome['periodFrom'], $outcome['expiry'], $outcome['pending']),
            $plan->round_off, InvoiceKind::Recharge, now(), null, $outcome['periodFrom'], $outcome['expiry'],
            $outcome['pending'] === null ? null : RechargeInvoice::validityText($outcome['pending']), $new->id, $old,
        );

        $moved = (string) Payment::query()->where('invoice_id', $old->id)->sum('amount');
        Payment::withTrashed()->where('invoice_id', $old->id)->update(['invoice_id' => $invoice->id]);
        Refund::query()->where('invoice_id', $old->id)->update(['invoice_id' => $invoice->id]);
        $this->cancelInvoice->handle($old->id, "Corrected: {$reason}", $invoice->number);

        $changes = Decimal::compare($moved, '0') > 0 ? ['payments_moved' => Decimal::round($moved, Currency::decimals())] : [];

        if ($refund !== null && Decimal::compare($refund->amount, '0') > 0) {
            Refund::query()->create([
                'invoice_id' => $invoice->id,
                'account_id' => $account->id,
                'payment_method_id' => $refund->methodId,
                'amount' => $refund->amount,
                'reference' => $refund->reference,
                'note' => "Corrected: {$reason}",
                'refunded_at' => now(),
                'user_id' => auth()->id(),
            ]);
            $changes['refund'] = Decimal::round($refund->amount, Currency::decimals());
            $changes['refund_method'] = (string) PaymentMethod::query()->whereKey($refund->methodId)->value('name');
        }

        $invoice->refreshStatus();
        $new->update(['invoice_id' => $invoice->id, 'amount' => $invoice->total]);

        return $changes;
    }

    /**
     * The recharge a chain of corrections started from.
     */
    private static function first(Recharge $recharge): Recharge
    {
        $seen = [];

        while ($recharge->corrects_id !== null && ! isset($seen[$recharge->id])) {
            $seen[$recharge->id] = true;
            $previous = Recharge::query()->find($recharge->corrects_id);

            if ($previous === null) {
                break;
            }

            $recharge = $previous;
        }

        return $recharge;
    }

    private static function expiryText(?CarbonInterface $expiry, ?int $pending): ?string
    {
        return $pending !== null ? ValidityUnit::firstLoginLabel($pending) : $expiry?->format(RechargeAccount::DATE_FORMAT);
    }
}
