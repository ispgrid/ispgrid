<?php

namespace App\Console\Commands;

use App\Support\NasWatch;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('nas:check-down')]
#[Description('Mark a NAS down or back up and alert the operator')]
class CheckNasDown extends Command
{
    public function handle(NasWatch $watch): int
    {
        foreach ($watch->check(CarbonImmutable::now()) as $change) {
            $this->info(($change['event'] === 'down' ? 'Down: ' : 'Back up: ').NasWatch::name($change['nas']));
        }

        return self::SUCCESS;
    }
}
