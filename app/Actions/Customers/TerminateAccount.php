<?php

namespace App\Actions\Customers;

use App\Actions\Billing\CancelInvoice;
use App\Actions\Billing\ReissueInvoice;
use App\Actions\Radius\SyncAccountToRadius;
use App\Billing\TerminationInvoice;
use App\Enums\AccountStatus;
use App\Enums\TerminateInvoice;
use App\Models\Account;
use App\Models\Recharge;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Ends the service: status Terminated, no plan, auto renew off, a waiting advance renewal cancelled, the expiry set to
 * now when it is still ahead and a first-login validity still waiting dropped. The unpaid invoice of the period that
 * runs (TerminationInvoice) is kept, cancelled or reissued for the days used, as staff chose; paid money is never
 * touched. The recharge's amount follows its invoice. The caller disconnects the customer. They come back by a status
 * change and a recharge.
 */
final class TerminateAccount
{
    public function __construct(private SyncAccountToRadius $sync, private CancelInvoice $cancelInvoice, private ReissueInvoice $reissueInvoice) {}

    /**
     * @throws ModelNotFoundException when the customer was deleted meanwhile
     * @throws InvalidArgumentException when the invoice choice is not offered for this customer (any more)
     */
    public function handle(int $accountId, string $note, TerminateInvoice $invoiceChoice = TerminateInvoice::Keep): void
    {
        $note = trim($note);

        DB::transaction(function () use ($accountId, $note, $invoiceChoice): void {
            $account = Account::query()->with('plan')->lockForUpdate()->findOrFail($accountId);
            $now = now();
            $offer = $invoiceChoice === TerminateInvoice::Keep ? null : TerminationInvoice::for($account, $now);

            if ($invoiceChoice !== TerminateInvoice::Keep && ! in_array($invoiceChoice->value, $offer?->choices() ?? [], true)) {
                throw new InvalidArgumentException('This invoice choice is not offered.');
            }

            $oldStatus = $account->status_id;
            $oldPlan = $account->plan?->name;
            $oldExpiry = $account->expiry;
            $endsNow = $oldExpiry !== null && $oldExpiry->greaterThan($now);

            CancelAdvanceRenewal::cancelWaiting($account);

            $invoiceChanges = $offer === null ? [] : $this->applyInvoiceChoice($offer, $invoiceChoice, $note, $now);

            $account->disableLogging();
            $account->update([
                'status_id' => AccountStatus::Terminated, 'plan_id' => null, 'auto_renew' => false,
                ...($endsNow ? ['expiry' => $now] : []),
                'hotspot_pending_validity' => null,
            ]);
            $this->sync->handle($account);

            activity()
                ->performedOn($account)
                ->event('terminated')
                ->withChanges([
                    'old' => ['status' => $oldStatus->label(), 'plan' => $oldPlan, ...($endsNow ? ['expiry' => $oldExpiry->format(RechargeAccount::DATE_FORMAT)] : [])],
                    'attributes' => [
                        'status' => AccountStatus::Terminated->label(), 'note' => $note,
                        ...($endsNow ? ['expiry' => $now->format(RechargeAccount::DATE_FORMAT)] : []),
                        ...$invoiceChanges,
                    ],
                ])
                ->log('terminated');
        }, attempts: 3);
    }

    /**
     * @return array<string, string> what the activity entry says about the invoice
     */
    private function applyInvoiceChoice(TerminationInvoice $offer, TerminateInvoice $choice, string $note, CarbonInterface $now): array
    {
        $old = $offer->invoice;
        $changes = ['invoice' => $old->number, 'invoice_choice' => $choice->value, 'old_total' => (string) $old->total];

        if ($choice === TerminateInvoice::Cancel) {
            $this->cancelInvoice->handle($old->id, "Terminated: {$note}");
            Recharge::query()->whereKey($offer->recharge->id)->update(['amount' => '0']);

            return $changes;
        }

        $new = $this->reissueInvoice->handle($old->id, $offer->daysUsedLines($now), $offer->roundOff(), $now,
            "Terminated, charged {$offer->usedDays} of {$offer->totalDays} days: {$note}", $now);

        return [...$changes, 'new_invoice' => $new->number, 'new_total' => (string) $new->total];
    }
}
