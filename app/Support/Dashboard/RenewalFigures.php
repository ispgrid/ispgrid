<?php

namespace App\Support\Dashboard;

use App\Enums\AccountStatus;
use App\Enums\AdvanceRenewalStatus;
use App\Models\Account;
use App\Models\Recharge;
use App\Models\User;
use Carbon\CarbonPeriod;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Eloquent\SoftDeletingScope;

/**
 * What the renewals dashboard shows beyond the cards: who expires on each of the next 14 days (and how many of them
 * have no renewal set), how many renewals came before the old expiry per month, and the list of who expires today.
 * Active customers only, counted the way the customer list counts them.
 */
final class RenewalFigures
{
    public const FORECAST_DAYS = 14;

    public const ON_TIME_MONTHS = 6;

    public const TODAY_ROWS = 10;

    /**
     * One entry per day from today, oldest first. Today counts only what has not expired yet.
     *
     * @return list<array{day: string, label: string, short: string, total: int, none: int}>
     */
    public static function forecast(): array
    {
        $from = now()->toImmutable();
        $until = $from->startOfDay()->addDays(self::FORECAST_DAYS);
        $rows = self::active()->where('expiry', '>=', $from)->where('expiry', '<', $until)
            ->selectRaw('DATE(expiry) AS day, COUNT(*) AS total')
            ->selectRaw('SUM(CASE WHEN auto_renew = 0 AND NOT EXISTS (SELECT 1 FROM advance_renewals WHERE advance_renewals.account_id = accounts.id AND advance_renewals.status = ?) THEN 1 ELSE 0 END) AS none', [AdvanceRenewalStatus::Waiting->value])
            ->groupByRaw('DATE(expiry)')->toBase()->get()->keyBy('day');

        $days = [];
        foreach (CarbonPeriod::create($from->startOfDay(), '1 day', $until->subDay()) as $day) {
            $row = $rows[$day->format('Y-m-d')] ?? null;
            $days[] = [
                'day' => $day->format('Y-m-d'),
                'label' => $day->translatedFormat('D j'),
                'short' => $day->format('j'),
                'total' => (int) ($row->total ?? 0),
                'none' => (int) ($row->none ?? 0),
            ];
        }

        return $days;
    }

    /**
     * Per month, the last 6 months up to this one: the share (0 to 100) of renewals made before the expiry they
     * extended, or null in a month without renewals. Cancelled recharges, plan switches and first activations (no old
     * expiry) do not count.
     *
     * @return list<array{month: string, label: string, renewals: int, percent: ?int}>
     */
    public static function onTime(): array
    {
        $until = now()->toImmutable()->startOfMonth()->addMonthNoOverflow();
        $from = $until->subMonthsNoOverflow(self::ON_TIME_MONTHS);
        $rows = Recharge::query()->counted()->whereNotNull('old_expiry')
            ->where('created_at', '>=', $from)->where('created_at', '<', $until)
            ->selectRaw("DATE_FORMAT(created_at, '%Y-%m') AS month, COUNT(*) AS renewals, SUM(CASE WHEN created_at <= old_expiry THEN 1 ELSE 0 END) AS on_time")
            ->groupByRaw("DATE_FORMAT(created_at, '%Y-%m')")->toBase()->get()->keyBy('month');

        $months = [];
        foreach (CarbonPeriod::create($from, '1 month', $until->subMonthNoOverflow()) as $month) {
            $row = $rows[$month->format('Y-m')] ?? null;
            $renewals = (int) ($row->renewals ?? 0);
            $months[] = [
                'month' => $month->format('Y-m'),
                'label' => $month->translatedFormat('M'),
                'renewals' => $renewals,
                'percent' => $renewals === 0 ? null : (int) round(((int) $row->on_time) * 100 / $renewals),
            ];
        }

        return $months;
    }

    /**
     * Who expires between now and midnight, soonest first, for staff who see customers.
     *
     * @return list<array{username: string, name: ?string, plan: ?string, expires: string, renewal: bool, href: string}>
     */
    public static function expiringToday(User $user): array
    {
        if (! $user->can('viewAny', Account::class)) {
            return [];
        }

        return array_values(self::active()->whereBetween('expiry', [now(), now()->endOfDay()])
            ->with(['plan' => fn (Relation $plan) => $plan->withoutGlobalScope(SoftDeletingScope::class), 'waitingRenewal'])
            ->orderBy('expiry')->orderBy('username')->limit(self::TODAY_ROWS)->get()
            ->map(fn (Account $account): array => [
                'username' => $account->username,
                'name' => $account->fullname,
                'plan' => $account->plan?->name,
                'expires' => $account->expiry->format('H:i'),
                'renewal' => $account->auto_renew || $account->waitingRenewal !== null,
                'href' => route('customers.show', $account),
            ])->all());
    }

    /**
     * @return Builder<Account>
     */
    private static function active(): Builder
    {
        return Account::query()->core()->where('status_id', AccountStatus::Active);
    }
}
