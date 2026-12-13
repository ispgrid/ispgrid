<?php

namespace App\Console\Commands;

use App\Models\Nas;
use App\Models\OnlineSnapshot;
use App\Models\Radacct;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('dashboard:snapshot-online')]
#[Description('Record how many customers are online on each NAS, for the dashboard charts')]
class SnapshotOnline extends Command
{
    public function handle(): int
    {
        $now = now()->startOfMinute();
        $online = Radacct::query()->open()->groupBy('nasipaddress')->selectRaw('nasipaddress, COUNT(DISTINCT username) AS online')
            ->toBase()->pluck('online', 'nasipaddress');

        $rows = Nas::query()->get(['id', 'nasname'])->map(fn (Nas $nas): array => [
            'nas_id' => $nas->id,
            'taken_at' => $now,
            'online' => (int) ($online[$nas->nasname] ?? 0),
        ])->all();

        if ($rows !== []) {
            OnlineSnapshot::query()->insert($rows);
        }

        OnlineSnapshot::query()->where('taken_at', '<', $now->subDays(OnlineSnapshot::KEEP_DAYS))->delete();

        return self::SUCCESS;
    }
}
