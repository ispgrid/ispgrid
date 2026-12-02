<?php

namespace App\Jobs;

use App\Models\NotificationProvider;
use App\Notifications\OperatorAlerts;
use App\Notifications\Redactor;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Sends one operator alert to Telegram. A retryable failure is tried again after 1, 5 and 15 minutes (or the wait
 * Telegram asked for). The last failure is kept for the Operator alerts page; a sent alert clears it.
 */
class SendOperatorAlert implements ShouldQueue
{
    use Queueable;

    public const LAST_FAILURE = 'operator-alerts.last-failure';

    private const BACKOFF = [60, 300, 900];

    public int $tries = 4;

    public int $timeout = 30;

    /**
     * On the notifications queue, so a slow Telegram never holds up Disconnect-Requests on the default one.
     */
    public function __construct(public string $text)
    {
        $this->onQueue('notifications');
    }

    public function handle(): void
    {
        $config = NotificationProvider::query()->where('provider', OperatorAlerts::PROVIDER)->first();
        $telegram = OperatorAlerts::telegram();

        // Switched off since it was queued: drop it quietly.
        if ($config === null || ! $config->enabled || $telegram === null) {
            return;
        }

        $result = $telegram->send($this->text);

        if ($result->sent) {
            Cache::forget(self::LAST_FAILURE);

            return;
        }

        if ($result->retryable && $this->attempts() < $this->tries) {
            $this->release($result->retryAfterSeconds ?? self::BACKOFF[$this->attempts() - 1]);

            return;
        }

        Cache::forever(self::LAST_FAILURE, ['at' => now()->toIso8601String(), 'reason' => $result->reason]);
    }

    /**
     * An exception (not a Telegram answer) that ends the last try is kept too.
     */
    public function failed(?Throwable $exception): void
    {
        $token = NotificationProvider::settingsFor(OperatorAlerts::PROVIDER)['bot_token'] ?? '';

        Cache::forever(self::LAST_FAILURE, ['at' => now()->toIso8601String(), 'reason' => Redactor::scrub($exception?->getMessage() ?? '', [$token])]);
    }
}
