<?php

namespace App\Support;

use App\Enums\AccountStatus;
use App\Models\User;
use Carbon\CarbonImmutable;
use Spatie\Activitylog\Models\Activity;
use Throwable;

/**
 * One customer activity entry as the Activity tab's timeline shows it: a plain sentence, a colour (tone) and an
 * icon by kind, who did it ("Name (email)" or System), the comment or remark, and the changed fields for a
 * details change or an event it has no sentence for. Events without a sentence (older ones, add-ons') read as
 * their ActivityFormatter label.
 */
final class ActivityTimeline
{
    /**
     * How the activity log stores dates (RechargeAccount::DATE_FORMAT).
     */
    private const STORED_DATE = 'Y-m-d H:i';

    /**
     * @param  string  $dateFormat  the app's date format, without a time
     * @return array{id: int, day: string, time: string, tone: string, icon: string, sentence: string, by: string, note: ?string, changes: list<array{field: string, old: ?string, new: ?string}>}
     */
    public static function entry(Activity $activity, string $dateFormat): array
    {
        $changes = collect($activity->attribute_changes ?? [])->toArray();
        $old = $changes['old'] ?? [];
        $new = $changes['attributes'] ?? [];
        $sentence = self::sentence($activity, $old, $new, $dateFormat);

        return [
            'id' => $activity->id,
            'day' => $activity->created_at->format($dateFormat),
            'time' => $activity->created_at->format('H:i'),
            'tone' => self::tone((string) $activity->event, $new),
            'icon' => self::icon((string) $activity->event),
            'sentence' => $sentence ?? ActivityFormatter::eventLabel($activity).'.',
            'by' => self::by($activity),
            'note' => self::text($new['note'] ?? $new['remark'] ?? $new['comment'] ?? $new['reason'] ?? null),
            'changes' => $sentence === null || in_array($activity->event, ['updated', 'payment-edited'], true) ? ActivityFormatter::changes($activity) : [],
        ];
    }

    /**
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     */
    private static function sentence(Activity $activity, array $old, array $new, string $dateFormat): ?string
    {
        $date = fn (mixed $value): string => self::date($value, $dateFormat);
        $money = fn (mixed $value): string => Money::fromSettings()->format((string) ($value ?? '0'));
        $from = fn (): string => self::periodStart($activity, $old['expiry'] ?? null, $dateFormat);
        $period = fn (): array => ['plan' => self::text($new['plan'] ?? null) ?? __('none'), 'from' => $from(), 'to' => $date($new['expiry'] ?? null), 'amount' => $money($new['amount'] ?? null)];

        $sentences = [
            'created' => fn (): string => __('Customer created.'),
            'recharged' => fn (): string => __('Recharged: :plan, :from to :to, :amount.', $period()),
            'plan-changed' => fn (): string => __('Plan changed from :old to :new, now to :to, :amount.', [
                'old' => self::text($old['plan'] ?? null) ?? __('none'), 'new' => self::text($new['plan'] ?? null) ?? __('none'),
                'to' => $date($new['expiry'] ?? null), 'amount' => $money($new['amount'] ?? null),
            ]),
            'plan-switched' => fn (): string => __('Plan switched from :old to :new.', [
                'old' => self::text($old['plan'] ?? null) ?? __('none'), 'new' => self::text($new['plan'] ?? null) ?? __('none'),
            ]),
            'recharge-cancelled' => fn (): string => __('Recharge cancelled: expiry back to :expiry, plan :plan.', [
                'expiry' => $date($new['expiry'] ?? null), 'plan' => self::text($new['plan'] ?? null) ?? __('none'),
            ]),
            'advance-booked' => fn (): string => __('Advance renewal booked: :plan from :from, :amount.', [
                'plan' => self::text($new['plan'] ?? null) ?? __('none'), 'from' => $date($new['starts'] ?? null), 'amount' => $money($new['amount'] ?? null),
            ]),
            'advance-started' => fn (): string => __('Advance renewal started: :plan, :from to :to, :amount.', $period()),
            'advance-cancelled' => fn (): string => __('Advance renewal cancelled.'),
            'advance-moved' => fn (): string => __('Advance renewal moved to start :from.', ['from' => $date($new['starts'] ?? null)]),
            'auto-renewed' => fn (): string => __('Auto renewed: :plan, :from to :to, :amount.', $period()),
            'auto-renew-skipped' => fn (): string => __('Auto renew skipped: :reason.', ['reason' => self::text($new['reason'] ?? null) ?? '']),
            'expired' => fn (): string => __('Plan expired: :plan ended :expiry.', ['plan' => self::text($new['plan'] ?? null) ?? __('none'), 'expiry' => $date($new['expiry'] ?? null)]),
            'expiry-changed' => fn (): string => __('Expiry changed from :old to :new.', ['old' => $date($old['expiry'] ?? null), 'new' => $date($new['expiry'] ?? null)]),
            'own-speed-set' => fn (): string => ($new['until'] ?? null) === null
                ? __('Override speed set to :speed with no end date.', ['speed' => self::text($new['speed'] ?? null) ?? ''])
                : __('Override speed set to :speed until :until.', ['speed' => self::text($new['speed'] ?? null) ?? '', 'until' => $date($new['until'])]),
            'own-speed-removed' => fn (): string => __('Override speed removed.'),
            'own-speed-ended' => fn (): string => __('Override speed ended.'),
            'terminated' => fn (): string => match ($new['invoice_choice'] ?? null) {
                'cancel' => __('Terminated. Invoice :number cancelled.', ['number' => self::text($new['invoice'] ?? null) ?? '']),
                'days-used' => __('Terminated. Invoice :number replaced by :new for the days used, :amount.', [
                    'number' => self::text($new['invoice'] ?? null) ?? '', 'new' => self::text($new['new_invoice'] ?? null) ?? '', 'amount' => $money($new['new_total'] ?? null),
                ]),
                default => __('Terminated.'),
            },
            'recharge-corrected' => fn (): string => __('Recharge corrected: :old to :new, expiry :expiry, :amount.', [
                'old' => self::text($old['plan'] ?? null) ?? __('none'), 'new' => self::text($new['plan'] ?? null) ?? __('none'),
                'expiry' => $date($new['expiry'] ?? null), 'amount' => $money($new['amount'] ?? null),
            ]).(isset($new['refund']) ? ' '.__('Refunded :amount by :method.', ['amount' => $money($new['refund']), 'method' => self::text($new['refund_method'] ?? null) ?? '']) : ''),
            'invoice-issued' => fn (): string => isset($new['replaces'])
                ? __('Invoice :number issued, :total, replacing :old.', ['number' => self::text($new['invoice'] ?? null) ?? '', 'total' => $money($new['total'] ?? null), 'old' => self::text($new['replaces']) ?? ''])
                : __('Invoice :number issued, :total.', ['number' => self::text($new['invoice'] ?? null) ?? '', 'total' => $money($new['total'] ?? null)]),
            'invoice-cancelled' => fn (): string => isset($new['replaced_by'])
                ? __('Invoice :number cancelled and replaced by :new.', ['number' => self::text($new['invoice'] ?? null) ?? '', 'new' => self::text($new['replaced_by']) ?? ''])
                : __('Invoice :number cancelled.', ['number' => self::text($new['invoice'] ?? null) ?? '']),
            'invoice-downloaded' => fn (): string => __('Invoice :number PDF opened.', ['number' => self::text($new['invoice'] ?? null) ?? '']),
            'receipt-downloaded' => fn (): string => __('Receipt :number for invoice :invoice opened.', ['number' => self::text($new['receipt'] ?? null) ?? '', 'invoice' => self::text($new['invoice'] ?? null) ?? '']),
            'payment-recorded' => fn (): string => __('Payment of :amount by :method recorded for invoice :number.', [
                'amount' => $money($new['amount'] ?? null), 'method' => self::text($new['method'] ?? null) ?? '', 'number' => self::text($new['invoice'] ?? null) ?? '',
            ]),
            'payment-edited' => fn (): string => __('Payment :receipt on invoice :number changed.', [
                'receipt' => self::text($activity->properties->get('receipt')) ?? '', 'number' => self::text($activity->properties->get('invoice')) ?? '',
            ]),
            'payment-removed' => fn (): string => __('Payment of :amount removed from invoice :number.', ['amount' => $money($new['amount'] ?? null), 'number' => self::text($new['invoice'] ?? null) ?? '']),
            'online-payment' => fn (): string => ($new['status'] ?? null) === 'paid'
                ? __('Online payment of :amount received through :gateway.', ['amount' => $money($new['amount'] ?? null), 'gateway' => self::text($new['gateway'] ?? null) ?? ''])
                : __('Online payment of :amount through :gateway needs attention: :note', ['amount' => $money($new['amount'] ?? null), 'gateway' => self::text($new['gateway'] ?? null) ?? '', 'note' => self::text($new['note'] ?? null) ?? '']),
            'online-payment-handled' => fn (): string => __('Online payment of :amount marked handled: :note', ['amount' => $money($new['amount'] ?? null), 'note' => self::text($new['note'] ?? null) ?? '']),
            'status-changed' => fn (): string => __('Status changed from :old to :new.', ['old' => self::text($old['status'] ?? null) ?? '', 'new' => self::text($new['status'] ?? null) ?? '']),
            'updated' => fn (): string => __('Details changed.'),
        ];

        return isset($sentences[$activity->event]) ? $sentences[$activity->event]() : null;
    }

    /**
     * green: created or turned on; blue: plan and money; red: turned off, expired or failed; amber: changed;
     * grey: the rest.
     *
     * @param  array<string, mixed>  $new
     */
    private static function tone(string $event, array $new): string
    {
        return match ($event) {
            'created', 'restored', 'payment-recorded' => 'green',
            'online-payment' => ($new['status'] ?? null) === 'paid' ? 'green' : 'amber',
            'status-changed' => in_array($new['status'] ?? null, [AccountStatus::Active->label(), 'Active'], true) ? 'green' : 'red',
            'recharged', 'plan-changed', 'plan-switched', 'advance-booked', 'advance-started', 'advance-cancelled', 'advance-moved', 'auto-renewed', 'invoice-issued', 'recharge-corrected' => 'blue',
            'terminated', 'expired', 'deleted', 'disconnect-failed', 'recharge-cancelled', 'auto-renew-skipped', 'payment-removed', 'invoice-cancelled' => 'red',
            'updated', 'expiry-changed', 'own-speed-set', 'own-speed-removed', 'own-speed-ended', 'password-changed', 'username-changed', 'billing-changed', 'payment-edited' => 'amber',
            default => 'grey',
        };
    }

    /**
     * A Heroicons name (App\Support\Heroicons).
     */
    private static function icon(string $event): string
    {
        return match ($event) {
            'created', 'advance-booked', 'imported', 'invoice-issued', 'payment-recorded' => 'plus',
            'restored', 'status-changed' => 'check',
            'recharged', 'plan-changed', 'plan-switched', 'advance-started', 'auto-renewed', 'advance-moved', 'recharge-corrected' => 'arrow-path',
            'expired', 'auto-renew-skipped', 'disconnect-failed' => 'exclamation-triangle',
            'terminated', 'deleted', 'advance-cancelled', 'payment-removed', 'invoice-cancelled', 'recharge-cancelled' => 'no-symbol',
            'updated', 'expiry-changed', 'own-speed-set', 'own-speed-removed', 'own-speed-ended', 'billing-changed', 'payment-edited' => 'adjustments-horizontal',
            'password-changed', 'username-changed', 'unlocked' => 'key',
            'online-payment', 'online-payment-handled' => 'qr-code',
            'disconnected', 'session-disconnected' => 'x-circle',
            default => 'list-bullet',
        };
    }

    private static function by(Activity $activity): string
    {
        $causer = $activity->causer;

        return $causer instanceof User ? "{$causer->name} ({$causer->email})" : ActivityFormatter::causerName($activity);
    }

    /**
     * Where a recharge's period starts: the old expiry when it was still ahead (an early recharge, an advance or
     * auto renewal), otherwise when the entry was written.
     */
    private static function periodStart(Activity $activity, mixed $oldExpiry, string $dateFormat): string
    {
        $old = self::parse($oldExpiry);
        $start = $old !== null && $old->greaterThan($activity->created_at) ? $old : CarbonImmutable::instance($activity->created_at);

        return $start->format($dateFormat.' H:i');
    }

    /**
     * A stored date in the app's format; anything else (a validity waiting for the first login) as it is.
     */
    private static function date(mixed $value, string $dateFormat): string
    {
        $parsed = self::parse($value);

        return $parsed?->format($dateFormat.' H:i') ?? (self::text($value) ?? __('none'));
    }

    private static function parse(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        try {
            return CarbonImmutable::createFromFormat('!'.self::STORED_DATE, $value) ?: null;
        } catch (Throwable) {
            return null;
        }
    }

    private static function text(mixed $value): ?string
    {
        return is_scalar($value) && (string) $value !== '' ? (string) $value : null;
    }
}
