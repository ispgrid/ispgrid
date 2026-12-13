<?php

namespace App\Support\Dashboard;

use App\Models\Ip;
use App\Models\IpRange;
use App\Models\Nas;
use App\Models\OnlineSnapshot;
use App\Models\Radacct;
use App\Models\Radpostauth;
use App\Models\UsageDay;
use App\Models\User;
use App\Support\NasWatch;
use App\Support\Units;
use Carbon\CarbonPeriod;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The network as the dashboard shows it: each NAS with who is online on it, the day's sessions, refused logins and
 * data against yesterday, how full every IP range is, and the online count per hour from the 5-minute snapshots.
 */
final class NetworkFigures
{
    /**
     * Every NAS, the ones that are down first, then by name. The link opens the NAS page for staff allowed to see it.
     *
     * @return list<array{id: int, name: string, up: bool, online: int, heard: ?string, down_for: ?string, href: ?string}>
     */
    public static function routers(User $user): array
    {
        $online = Radacct::query()->open()->groupBy('nasipaddress')->selectRaw('nasipaddress, COUNT(DISTINCT username) AS online')
            ->toBase()->pluck('online', 'nasipaddress');
        $href = $user->can('viewAny', Nas::class) ? route('routers.index') : null;
        $now = now();

        return array_values(Nas::query()->get()
            ->map(fn (Nas $nas): array => [
                'id' => $nas->id,
                'name' => NasWatch::name($nas),
                'up' => $nas->down_since === null,
                'online' => (int) ($online[$nas->nasname] ?? 0),
                'heard' => $nas->last_heard_at?->diffForHumans(),
                'down_for' => $nas->down_since === null ? null : NasWatch::downFor($nas->down_since, $now),
                'href' => $href,
            ])
            ->sortBy([['up', 'asc'], ['name', 'asc']])
            ->values()->all());
    }

    /**
     * Sessions started today, logins refused today, and the data used today and yesterday.
     *
     * @return array{sessions: int, refused: int, data_today: string, data_yesterday: string, bytes_today: int, bytes_yesterday: int}
     */
    public static function today(): array
    {
        $today = now()->startOfDay();
        $bytes = DB::table((new UsageDay)->getTable())->where('day', '>=', $today->subDay()->toDateString())->groupBy('day')
            ->selectRaw('day, SUM(bytes_in + bytes_out) AS bytes')->pluck('bytes', 'day');
        $bytesToday = (int) ($bytes[$today->toDateString()] ?? 0);
        $bytesYesterday = (int) ($bytes[$today->subDay()->toDateString()] ?? 0);

        return [
            'sessions' => Radacct::query()->where('acctstarttime', '>=', $today)->count(),
            'refused' => Radpostauth::query()->where('authdate', '>=', $today)->where('reply', '!=', 'Access-Accept')->count(),
            'data_today' => Units::bytes($bytesToday),
            'data_yesterday' => Units::bytes($bytesYesterday),
            'bytes_today' => $bytesToday,
            'bytes_yesterday' => $bytesYesterday,
        ];
    }

    /**
     * Every IP range with how many of its usable addresses are given out, fullest first.
     *
     * @return list<array{range: string, used: int, total: int, percent: int}>
     */
    public static function ranges(): array
    {
        return array_values(IpRange::query()
            ->withCount(['ips as given_out_count' => fn (Builder $query) => $query->whereIn('id', Ip::query()->givenOut()->select('id'))])
            ->orderBy('name')->get()
            ->map(function (IpRange $range): array {
                $total = count($range->usableAddresses());
                $used = (int) $range->getAttribute('given_out_count');

                return ['range' => $range->name.' ('.$range->network.')', 'used' => $used, 'total' => $total,
                    'percent' => $total === 0 ? 0 : (int) min(100, floor($used * 100 / $total))];
            })
            ->filter(fn (array $range): bool => $range['total'] > 0)
            ->sortByDesc('percent')->all());
    }

    /**
     * The highest number online in each of the last 24 hours, the current hour last: in total and per NAS id. An
     * hour without a snapshot is null.
     *
     * @return array{labels: list<string>, total: list<?float>, nas: array<int, list<?float>>}
     */
    public static function onlineByHour(): array
    {
        $until = now()->toImmutable()->startOfHour();
        $from = $until->subHours(23);
        $snapshots = OnlineSnapshot::query()->where('taken_at', '>=', $from)->orderBy('taken_at')->get(['nas_id', 'taken_at', 'online']);

        $hours = [];
        foreach (CarbonPeriod::create($from, '1 hour', $until) as $hour) {
            $hours[$hour->format('Y-m-d H')] = $hour->format('H:i');
        }

        $total = [];
        foreach ($snapshots->groupBy(fn (OnlineSnapshot $row): string => $row->taken_at->format('Y-m-d H:i')) as $moment => $rows) {
            $hour = substr((string) $moment, 0, 13);
            $total[$hour] = max($total[$hour] ?? 0, (int) $rows->sum('online'));
        }

        $perNas = [];
        foreach ($snapshots as $row) {
            $hour = $row->taken_at->format('Y-m-d H');
            $perNas[$row->nas_id][$hour] = max($perNas[$row->nas_id][$hour] ?? 0, $row->online);
        }

        $series = fn (array $values): array => array_map(fn (string $hour): ?float => isset($values[$hour]) ? (float) $values[$hour] : null, array_keys($hours));

        return [
            'labels' => array_values($hours),
            'total' => $series($total),
            'nas' => array_map($series, $perNas),
        ];
    }
}
