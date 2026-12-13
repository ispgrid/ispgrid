<?php

namespace App\Support\Dashboard;

use App\Billing\BillingSettings;
use App\Billing\Decimal;
use App\Enums\InvoiceStatus;
use App\Enums\ServiceType;
use App\Models\Account;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\Plan;
use App\Models\Recharge;
use App\Models\Refund;
use App\Models\User;
use App\Support\Currency;
use App\Support\Money;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * The dashboard's money cards, for staff with View sales. With invoicing on: money collected (today, this month by
 * method, last month), invoiced this month and last month, and dues, plus Hotspot sales when Hotspot recharges are not
 * invoiced. With it off: sales from the recharge amounts. Collected is payments less refunds. Cancelled invoices,
 * removed payments and Free customers never count. Also the top plans of the month by sales.
 */
final class MoneyFigures
{
    /**
     * Each card carries its group (money, or attention for Dues), its tone, an icon and, where the panel keeps history,
     * a short trend with its caption.
     *
     * @return list<array{key: string, label: string, value: string, href: ?string, hint: ?string, group: string, tone: string, icon: string, trend: ?list<float>, caption: ?string}>
     */
    public static function cards(User $user): array
    {
        if (! $user->can('view-sales')) {
            return [];
        }

        $money = Money::fromSettings();
        $settings = BillingSettings::current();
        $today = now()->startOfDay();
        $month = now()->startOfMonth();
        $lastMonth = $month->subMonthNoOverflow();
        $week = now()->subDays(6);

        if (! $settings->enabled) {
            return [
                self::card('sales-today', __('Sales today'), $money->format(self::sales($today)), null, null, 'money', 'green', 'banknotes',
                    Trends::perDay(self::countedRecharges(), 'created_at', $week, 'SUM(amount)'), __('last 7 days')),
                self::card('sales-month', __('Sales this month'), $money->format(self::sales($month)), null, null, 'money', 'green', 'banknotes',
                    Trends::running(Trends::perDay(self::countedRecharges(), 'created_at', $month, 'SUM(amount)')), __('this month')),
                self::card('sales-last-month', __('Sales last month'), $money->format(self::sales($lastMonth, $month)), null, null, 'money', 'green', 'banknotes',
                    Trends::perMonth(self::countedRecharges(), 'created_at', 6, 'SUM(amount)'), __('6 months')),
            ];
        }

        $dues = self::sum(self::invoices(), 'balance');

        $cards = [
            self::card('collected-today', __('Collected today'), $money->format(self::collected($today)), null, null, 'money', 'green', 'banknotes',
                Trends::perDay(Payment::query(), 'paid_at', $week, 'SUM(amount)'), __('last 7 days')),
            self::card('collected-month', __('Collected this month'), $money->format(self::collected($month)), null, self::byMethod($month, $money), 'money', 'green', 'banknotes',
                Trends::running(Trends::perDay(Payment::query(), 'paid_at', $month, 'SUM(amount)')), __('this month')),
            self::card('collected-last-month', __('Collected last month'), $money->format(self::collected($lastMonth, $month)), null, null, 'money', 'green', 'banknotes',
                Trends::perMonth(Payment::query(), 'paid_at', 6, 'SUM(amount)'), __('6 months')),
            self::card('invoiced-month', __('Invoiced this month'), $money->format(self::sum(self::invoices()->where('issue_date', '>=', $month->toDateString()), 'total')), null, null,
                'money', 'neutral', 'document-text', Trends::running(Trends::perDay(self::invoices(), 'issue_date', $month, 'SUM(total)')), __('this month')),
            self::card('invoiced-last-month', __('Invoiced last month'), $money->format(self::sum(self::invoices()->where('issue_date', '>=', $lastMonth->toDateString())->where('issue_date', '<', $month->toDateString()), 'total')), null, null,
                'money', 'neutral', 'document-text', Trends::perMonth(self::invoices(), 'issue_date', 6, 'SUM(total)'), __('6 months')),
            self::card('dues', __('Dues'), $money->format($dues), $user->can('viewAny', Account::class) ? route('customers.index', ['dues' => 1]) : null, null,
                'attention', Decimal::compare($dues, '0') > 0 ? 'red' : 'neutral', 'banknotes'),
        ];

        if (! $settings->invoiceHotspot) {
            $hotspot = self::recharges($month)->whereNull('invoice_id')
                ->whereHas('account', fn (Builder $account) => $account->withTrashed()->where('service_type', ServiceType::Hotspot));

            if ($hotspot->exists()) {
                $cards[] = self::card('hotspot-month', __('Hotspot sales this month'), $money->format(self::sum($hotspot)), null, null, 'money', 'green', 'banknotes');
            }
        }

        return $cards;
    }

    public const MONTHS = 6;

    /**
     * The last 6 months up to this one, for View sales only: invoiced and collected with invoicing on, sales with it
     * off. Amounts are plain numbers for the charts.
     *
     * @return list<array{month: string, label: string, invoiced?: float, collected?: float, sales?: float}>
     */
    public static function months(User $user): array
    {
        if (! $user->can('view-sales')) {
            return [];
        }

        $first = now()->toImmutable()->startOfMonth()->subMonthsNoOverflow(self::MONTHS - 1);
        $series = BillingSettings::current()->enabled
            ? [
                'invoiced' => Trends::monthsToDate(self::invoices(), 'issue_date', self::MONTHS, 'SUM(total)'),
                'collected' => self::subtract(Trends::monthsToDate(Payment::query(), 'paid_at', self::MONTHS, 'SUM(amount)'),
                    Trends::monthsToDate(Refund::query(), 'refunded_at', self::MONTHS, 'SUM(amount)')),
            ]
            : ['sales' => Trends::monthsToDate(self::countedRecharges(), 'created_at', self::MONTHS, 'SUM(amount)')];

        $months = [];
        for ($index = 0; $index < self::MONTHS; $index++) {
            $month = $first->addMonthsNoOverflow($index);
            $months[] = ['month' => $month->format('Y-m'), 'label' => $month->translatedFormat('M')]
                + array_map(fn (array $values): float => $values[$index], $series);
        }

        return $months;
    }

    /**
     * Money per day this month, for View sales only: collected (payments less refunds) with invoicing on, sales with
     * it off.
     *
     * @return list<float>
     */
    public static function perDay(User $user): array
    {
        if (! $user->can('view-sales')) {
            return [];
        }

        $month = now()->startOfMonth();

        return BillingSettings::current()->enabled
            ? self::subtract(Trends::perDay(Payment::query(), 'paid_at', $month, 'SUM(amount)'), Trends::perDay(Refund::query(), 'refunded_at', $month, 'SUM(amount)'))
            : Trends::perDay(self::countedRecharges(), 'created_at', $month, 'SUM(amount)');
    }

    /**
     * This month's payments less refunds per payment method, largest first, for View sales with invoicing on.
     *
     * @return list<array{method: string, amount: string, value: float}>
     */
    public static function methods(User $user): array
    {
        if (! $user->can('view-sales') || ! BillingSettings::current()->enabled) {
            return [];
        }

        $money = Money::fromSettings();
        $totals = self::methodTotals(now()->startOfMonth());

        return array_map(fn (string $total, string $method): array => [
            'method' => $method, 'amount' => $money->format($total), 'value' => (float) $total,
        ], array_values($totals), array_keys($totals));
    }

    /**
     * Today against yesterday and this month against last month, for View sales only: sales with invoicing off,
     * collected and invoiced with it on. Change is today against yesterday in percent (null without yesterday);
     * so far is this month as a percentage of last month.
     *
     * @return list<array{key: string, label: string, today: string, yesterday: string, change: ?int, month: string, last_month: string, so_far: ?int}>
     */
    public static function comparison(User $user): array
    {
        if (! $user->can('view-sales')) {
            return [];
        }

        $today = now()->startOfDay();
        $yesterday = $today->subDay();
        $month = now()->startOfMonth();
        $lastMonth = $month->subMonthNoOverflow();
        $periods = [[$today, null], [$yesterday, $today], [$month, null], [$lastMonth, $month]];

        $rows = BillingSettings::current()->enabled
            ? [
                'collected' => [__('Collected'), fn ($since, $until): string => self::collected($since, $until)],
                'invoiced' => [__('Invoiced'), fn ($since, $until): string => self::sum(self::invoices()->where('issue_date', '>=', $since->toDateString())
                    ->when($until, fn (Builder $query) => $query->where('issue_date', '<', $until->toDateString())), 'total')],
            ]
            : ['sales' => [__('Sales'), fn ($since, $until): string => self::sales($since, $until)]];

        $money = Money::fromSettings();
        $percent = fn (string $value, string $base): ?int => Decimal::compare($base, '0') === 0 ? null : (int) round(((float) $value) * 100 / (float) $base);

        $result = [];
        foreach ($rows as $key => [$label, $amount]) {
            [$now, $before, $thisMonth, $previous] = array_map(fn (array $period): string => $amount(...$period), $periods);
            $result[] = [
                'key' => $key, 'label' => $label,
                'today' => $money->format($now), 'yesterday' => $money->format($before),
                'change' => $percent(Decimal::sub($now, $before), $before),
                'month' => $money->format($thisMonth), 'last_month' => $money->format($previous),
                'so_far' => $percent($thisMonth, $previous),
            ];
        }

        return $result;
    }

    /**
     * @param  list<float>  $values
     * @param  list<float>  $less
     * @return list<float>
     */
    private static function subtract(array $values, array $less): array
    {
        return array_map(fn (float $value, float $minus): float => round($value - $minus, 2), $values, $less);
    }

    /**
     * @param  ?list<float>  $trend
     * @return array{key: string, label: string, value: string, href: ?string, hint: ?string, group: string, tone: string, icon: string, trend: ?list<float>, caption: ?string}
     */
    private static function card(string $key, string $label, string $value, ?string $href, ?string $hint, string $group, string $tone, string $icon, ?array $trend = null, ?string $caption = null): array
    {
        return ['key' => $key, 'label' => $label, 'value' => $value, 'href' => $href, 'hint' => $hint, 'group' => $group, 'tone' => $tone, 'icon' => $icon, 'trend' => $trend, 'caption' => $caption];
    }

    /**
     * The 5 plans with the most sales this month (recharge amounts, Free customers left out), for View sales only.
     *
     * @return list<array{plan: string, recharges: int, amount: string, value: float}>
     */
    public static function topPlans(User $user): array
    {
        if (! $user->can('view-sales')) {
            return [];
        }

        $money = Money::fromSettings();
        $rows = self::recharges(now()->startOfMonth())->whereNotNull('plan_id')
            ->groupBy('plan_id')->selectRaw('plan_id, COUNT(*) AS recharges, SUM(amount) AS sold')
            ->orderByDesc('sold')->orderBy('plan_id')->limit(5)->toBase()->get();
        $names = Plan::withTrashed()->whereIn('id', $rows->pluck('plan_id'))->pluck('name', 'id');

        return array_values(array_map(fn (object $row): array => [
            'plan' => (string) ($names[$row->plan_id] ?? ''),
            'recharges' => (int) $row->recharges,
            'amount' => $money->format(Decimal::round((string) $row->sold, Currency::decimals())),
            'value' => (float) $row->sold,
        ], $rows->all()));
    }

    /**
     * @return Builder<Payment>
     */
    private static function payments(CarbonInterface $since, ?CarbonInterface $until = null): Builder
    {
        return Payment::query()->where('paid_at', '>=', $since)->when($until, fn (Builder $query) => $query->where('paid_at', '<', $until));
    }

    /**
     * @return Builder<Refund>
     */
    private static function refunds(CarbonInterface $since, ?CarbonInterface $until = null): Builder
    {
        return Refund::query()->where('refunded_at', '>=', $since)->when($until, fn (Builder $query) => $query->where('refunded_at', '<', $until));
    }

    /**
     * Money received in the period: payments less the refunds made in it.
     */
    private static function collected(CarbonInterface $since, ?CarbonInterface $until = null): string
    {
        return Decimal::round(Decimal::sub(self::sum(self::payments($since, $until)), self::sum(self::refunds($since, $until))), Currency::decimals());
    }

    /**
     * @return Builder<Invoice>
     */
    private static function invoices(): Builder
    {
        return Invoice::query()->where('status', '!=', InvoiceStatus::Cancelled);
    }

    /**
     * @return Builder<Recharge>
     */
    private static function recharges(CarbonInterface $since, ?CarbonInterface $until = null): Builder
    {
        return self::countedRecharges()->where('created_at', '>=', $since)->when($until, fn (Builder $query) => $query->where('created_at', '<', $until));
    }

    /**
     * The recharges that count as sales: not cancelled, not plan switches, not Free customers.
     *
     * @return Builder<Recharge>
     */
    private static function countedRecharges(): Builder
    {
        return Recharge::query()->counted()->whereHas('account', fn (Builder $account) => $account->withTrashed()->where('billing_free', false));
    }

    private static function sales(CarbonInterface $since, ?CarbonInterface $until = null): string
    {
        return self::sum(self::recharges($since, $until));
    }

    /**
     * "Cash 618.00, UPI 590.00": this month's payments less refunds per method.
     */
    private static function byMethod(CarbonInterface $since, Money $money): ?string
    {
        $sums = collect(self::methodTotals($since))->sortKeys();

        return $sums->isEmpty() ? null : $sums->map(fn (string $total, string $method): string => "{$method} {$money->format($total)}")->implode(', ');
    }

    /**
     * Payments less refunds since the date, per payment method name, largest first.
     *
     * @return array<string, string>
     */
    private static function methodTotals(CarbonInterface $since): array
    {
        $names = PaymentMethod::query()->pluck('name', 'id');
        $received = self::payments($since)->groupBy('payment_method_id')->selectRaw('payment_method_id, SUM(amount) AS total')->toBase()->pluck('total', 'payment_method_id');
        $refunded = self::refunds($since)->groupBy('payment_method_id')->selectRaw('payment_method_id, SUM(amount) AS total')->toBase()->pluck('total', 'payment_method_id');

        return $received->keys()->merge($refunded->keys())->unique()
            ->mapWithKeys(fn (int|string $id): array => [(string) ($names[$id] ?? '') => Decimal::round(Decimal::sub((string) ($received[$id] ?? '0'), (string) ($refunded[$id] ?? '0')), Currency::decimals())])
            ->sortByDesc(fn (string $total): float => (float) $total)->all();
    }

    /**
     * @param  Builder<Payment>|Builder<Refund>|Builder<Invoice>|Builder<Recharge>  $query
     */
    private static function sum(Builder $query, string $column = 'amount'): string
    {
        return Decimal::round((string) ($query->sum($column) ?: '0'), Currency::decimals());
    }
}
