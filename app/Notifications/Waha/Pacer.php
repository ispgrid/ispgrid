<?php

namespace App\Notifications\Waha;

use App\Enums\NotificationStatus;
use App\Models\NotificationLog;
use App\Models\WahaStatus;
use App\Notifications\Providers\WahaWhatsApp;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * How fast the panel sends from the WhatsApp number: one message, then a random 30 to 120 second gap, and at most
 * four messages to one customer number in an hour.
 */
final class Pacer
{
    public const MIN_GAP = 30;

    public const MAX_GAP = 120;

    public const PER_NUMBER_PER_HOUR = 4;

    public static function secondsToWait(WahaStatus $state, CarbonImmutable $now): int
    {
        if ($state->last_sent_at === null) {
            return 0;
        }

        return max(0, (int) ceil($now->diffInSeconds($state->last_sent_at->addSeconds($state->next_gap_seconds), false)));
    }

    public static function recordSend(CarbonImmutable $now): void
    {
        WahaStatus::current()->fill(['last_sent_at' => $now, 'next_gap_seconds' => random_int(self::MIN_GAP, self::MAX_GAP)])->save();
    }

    public static function sentToNumberLastHour(string $to, CarbonImmutable $now): int
    {
        return self::sentLastHour($to, $now)->count();
    }

    /**
     * Seconds until one more message may go to this number: 0 when it is under the hourly limit.
     */
    public static function secondsUntilNumberFree(string $to, CarbonImmutable $now): int
    {
        $sent = self::sentLastHour($to, $now)->orderByDesc('sent_at')->limit(self::PER_NUMBER_PER_HOUR)->pluck('sent_at');

        if ($sent->count() < self::PER_NUMBER_PER_HOUR) {
            return 0;
        }

        $oldest = CarbonImmutable::parse($sent->last());

        return max(1, (int) ceil($now->diffInSeconds($oldest->addHour(), false)));
    }

    /**
     * @return Builder<NotificationLog>
     */
    private static function sentLastHour(string $to, CarbonImmutable $now): Builder
    {
        return NotificationLog::query()->where('provider', WahaWhatsApp::key())->where('to', $to)
            ->where('status', NotificationStatus::Sent)->where('sent_at', '>', $now->subHour());
    }
}
