<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Sends one WAHA notification_log row. Runs on whatsapp-now (instant messages) or whatsapp-later (scheduled
 * reminders), both served by the one ispgrid-whatsapp worker, so messages leave the number one at a time.
 */
class SendWahaMessage implements ShouldQueue
{
    use Queueable;

    public function __construct(public int $logId) {}

    public function handle(): void {}
}
