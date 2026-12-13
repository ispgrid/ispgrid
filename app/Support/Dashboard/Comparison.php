<?php

namespace App\Support\Dashboard;

use App\Models\Account;
use App\Models\Recharge;
use App\Models\User;
use App\Support\Units;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The Daily briefing's figures table: today against yesterday and this month against last month. The money rows come
 * from MoneyFigures (View sales only); new customers, renewed customers and data used follow for staff who see
 * customers.
 */
final class Comparison
{
    /**
     * @return list<array{key: string, label: string, today: string, yesterday: string, change: ?int, month: string, last_month: string, so_far: ?int}>
     */
    public static function rows(User $user): array
    {
        $rows = MoneyFigures::comparison($user);

        if (! $user->can('viewAny', Account::class)) {
            return $rows;
        }

        $count = fn (int $value): string => number_format($value);
        $usage = DB::table(config('ispgrid.usage_database').'.usage_daily');

        $rows[] = self::row('new', __('New customers'), $count, fn (CarbonInterface $since, ?CarbonInterface $until): int => Account::query()->core()
            ->where('created_at', '>=', $since)->when($until, fn (Builder $query) => $query->where('created_at', '<', $until))->count());
        $rows[] = self::row('renewed', __('Renewed'), $count, fn (CarbonInterface $since, ?CarbonInterface $until): int => Recharge::query()->counted()
            ->whereHas('account', fn (Builder $account) => $account->core())
            ->where('created_at', '>=', $since)->when($until, fn (Builder $query) => $query->where('created_at', '<', $until))
            ->distinct()->count('account_id'));
        $rows[] = self::row('data', __('Data used'), fn (int $bytes): string => Units::bytes($bytes), fn (CarbonInterface $since, ?CarbonInterface $until): int => (int) (clone $usage)
            ->where('day', '>=', $since->toDateString())->when($until, fn ($query) => $query->where('day', '<', $until->toDateString()))
            ->sum(DB::raw('bytes_in + bytes_out')));

        return $rows;
    }

    /**
     * @param  callable(int): string  $format
     * @param  callable(CarbonInterface, ?CarbonInterface): int  $value
     * @return array{key: string, label: string, today: string, yesterday: string, change: ?int, month: string, last_month: string, so_far: ?int}
     */
    private static function row(string $key, string $label, callable $format, callable $value): array
    {
        $today = now()->startOfDay();
        $month = now()->startOfMonth();
        [$now, $before, $thisMonth, $previous] = [
            $value($today, null), $value($today->subDay(), $today), $value($month, null), $value($month->subMonthNoOverflow(), $month),
        ];
        $percent = fn (int $part, int $base): ?int => $base === 0 ? null : (int) round($part * 100 / $base);

        return [
            'key' => $key, 'label' => $label,
            'today' => $format($now), 'yesterday' => $format($before), 'change' => $percent($now - $before, $before),
            'month' => $format($thisMonth), 'last_month' => $format($previous), 'so_far' => $percent($thisMonth, $previous),
        ];
    }
}
