<?php

namespace App\Support;

use App\Models\AppSetting;
use App\Models\Nas;
use App\Models\Radacct;
use App\Models\Radpostauth;
use App\Notifications\OperatorAlerts;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;

/**
 * Tells when a NAS goes down and when it comes back (nas:check-down). Routers send accounting every 5 minutes, so a
 * NAS that had customers online and sent nothing for 10 minutes is down. A NAS whose customers all logged off is
 * quiet, not down. The state lives on the NAS (last_heard_at, down_since), so a long outage is never forgotten.
 */
final class NasWatch
{
    /** Minutes without authentication or accounting after which a busy NAS counts as down. */
    public const DOWN_MINUTES = 10;

    /** How long before the last thing heard a session closed as stale still counts as online then (one update). */
    private const STALE_WINDOW_MINUTES = 6;

    /**
     * Updates every live NAS and alerts on each change.
     *
     * @return list<array{nas: Nas, event: 'down'|'up'}>
     */
    public function check(CarbonImmutable $now): array
    {
        $dayAgo = $now->subDay();
        $open = Radacct::query()
            ->whereNull('acctstoptime')
            ->groupBy('nasipaddress')
            ->selectRaw('nasipaddress, MAX(COALESCE(acctupdatetime, acctstarttime)) AS heard, COUNT(*) AS sessions')
            ->toBase()
            ->get()
            ->keyBy('nasipaddress');
        $closed = $this->latest(Radacct::query()->where('acctstoptime', '>=', $dayAgo)->toBase(), 'acctstoptime');
        $logins = $this->latest(Radpostauth::query()->where('authdate', '>=', $dayAgo)->toBase(), 'authdate');
        $changes = [];

        foreach (Nas::query()->orderBy('id')->get() as $nas) {
            $heard = collect([$nas->last_heard_at, $open->get($nas->nasname)?->heard, $closed->get($nas->nasname), $logins->get($nas->nasname)])
                ->filter()
                ->map(fn (mixed $time): CarbonImmutable => CarbonImmutable::parse($time))
                ->max();

            if ($heard === null) {
                continue;
            }

            $values = $nas->last_heard_at?->equalTo($heard) ? [] : ['last_heard_at' => $heard];

            if ($nas->down_since !== null && $heard->gt($nas->down_since)) {
                $changes[] = ['nas' => $nas, 'event' => 'up'];
                $this->cameBack($nas, $heard);
                $values['down_since'] = null;
            } elseif ($nas->down_since === null && $heard->lte($now->subMinutes(self::DOWN_MINUTES))) {
                $online = (int) ($open->get($nas->nasname)->sessions ?? 0) + $this->closedAsStale($nas, $heard);

                if ($online > 0) {
                    $changes[] = ['nas' => $nas, 'event' => 'down'];
                    $this->wentDown($nas, $heard, $online);
                    $values['down_since'] = $heard;
                }
            }

            if ($values !== []) {
                // The query builder, not save(): updated_at tells the NAS page when the NAS was last edited.
                Nas::query()->whereKey($nas->id)->toBase()->update($values);
            }
        }

        return $changes;
    }

    /**
     * The latest time per NAS address in a column of an indexed, time-limited query.
     *
     * @param  'acctstoptime'|'authdate'  $column
     * @return Collection<string, string>
     */
    private function latest(Builder $query, string $column): Collection
    {
        return $query->groupBy('nasipaddress')
            ->selectRaw("nasipaddress, MAX({$column}) AS heard")
            ->pluck('heard', 'nasipaddress');
    }

    /**
     * Sessions radius:close-stale closed when the NAS stopped talking: customers that were online when it went quiet.
     */
    private function closedAsStale(Nas $nas, CarbonImmutable $heard): int
    {
        return Radacct::query()
            ->where('acctstoptime', '>=', $heard->subMinutes(self::STALE_WINDOW_MINUTES))
            ->where('nasipaddress', $nas->nasname)
            ->where('acctterminatecause', 'Stale-Session')
            ->count();
    }

    private function wentDown(Nas $nas, CarbonImmutable $heard, int $online): void
    {
        $since = $heard->format(AppSetting::valueOf('date_format', 'd/m/Y').' H:i');

        activity()->performedOn($nas)->event('went-down')
            ->withChanges(['attributes' => ['last_heard' => $since, 'online' => $online]])
            ->log('went-down');

        OperatorAlerts::send(OperatorAlerts::NAS_DOWN, __('NAS :nas is down. Nothing heard since :time; :count customers were online.', [
            'nas' => self::name($nas),
            'time' => $since,
            'count' => $online,
        ]));
    }

    private function cameBack(Nas $nas, CarbonImmutable $heard): void
    {
        $downFor = self::downFor($nas->down_since, $heard);

        activity()->performedOn($nas)->event('came-back')
            ->withChanges(['attributes' => ['down_for' => $downFor]])
            ->log('came-back');

        OperatorAlerts::send(OperatorAlerts::NAS_UP, __('NAS :nas is back up after :time.', ['nas' => self::name($nas), 'time' => $downFor]));
    }

    /**
     * "Tower-1 (10.0.0.1)", or the address alone when the NAS has no name.
     */
    public static function name(Nas $nas): string
    {
        return $nas->shortname === null || $nas->shortname === '' ? $nas->nasname : $nas->shortname.' ('.$nas->nasname.')';
    }

    /**
     * How long a NAS has been (or was) down, e.g. "47 minutes" or "2 hours 5 minutes".
     */
    public static function downFor(DateTimeInterface $since, DateTimeInterface $until): string
    {
        return CarbonImmutable::instance($since)->diffForHumans($until, ['syntax' => CarbonImmutable::DIFF_ABSOLUTE, 'parts' => 2]);
    }
}
