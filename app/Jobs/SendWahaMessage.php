<?php

namespace App\Jobs;

use App\Enums\NotificationStatus;
use App\Jobs\Concerns\ChecksNotificationStillDue;
use App\Models\NotificationLog;
use App\Models\WahaStatus;
use App\Notifications\MessageDocuments;
use App\Notifications\NotificationRegistry;
use App\Notifications\Notifier;
use App\Notifications\Providers\WahaWhatsApp;
use App\Notifications\Redactor;
use App\Notifications\SendResult;
use App\Notifications\Waha\Pacer;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Support\Sleep;
use Throwable;

/**
 * Sends one WAHA notification_log row. Runs on whatsapp-now (instant messages) or whatsapp-later (scheduled
 * reminders), both served by the one ispgrid-whatsapp worker, so messages leave the number one at a time, a random
 * 30 to 120 seconds apart. Waiting (for the gap, a session that is down, a WhatsApp limit, the per-number limit)
 * never uses one of the message's tries; a message still unsent a day after it was queued fails.
 */
class SendWahaMessage implements ShouldQueue
{
    use ChecksNotificationStillDue, Queueable;

    private const MAX_TRIES = 5;

    public int $timeout = 300;

    /**
     * @param  ?int  $until  when to give up (a Unix time): a day after it was queued, also when queued again by Retry
     */
    public function __construct(public int $logId, public ?int $until = null) {}

    public function retryUntil(): DateTimeInterface
    {
        if ($this->until !== null) {
            return CarbonImmutable::createFromTimestamp($this->until);
        }

        $created = NotificationLog::query()->whereKey($this->logId)->value('created_at');

        return CarbonImmutable::parse($created ?? now())->addDay();
    }

    public function handle(NotificationRegistry $registry): void
    {
        $log = NotificationLog::query()->find($this->logId);

        if (! self::isQueued($log)) {
            return;
        }

        $stop = self::stopReason($log, $registry);
        $provider = $stop === null ? self::providerFor($log, $registry) : null;

        if ($stop !== null || ! $provider instanceof WahaWhatsApp) {
            self::finish($log, ['status' => NotificationStatus::Failed, 'error' => $stop ?? __('The provider is switched off.')]);

            return;
        }

        $now = CarbonImmutable::now();
        $state = WahaStatus::current();

        // "Expires tomorrow" is wrong the day after: a reminder goes out on the day it was made, inside the hours.
        if ($log->scheduled && (! Notifier::withinHours($now) || ! $log->created_at->isSameDay($now))) {
            self::finish($log, ['status' => NotificationStatus::Failed, 'error' => __('Not sent within today\'s sending hours.')]);

            return;
        }

        if ($log->scheduled && $state->isLimited($now)) {
            $this->release(min(900, max(60, (int) ceil($now->diffInSeconds($state->limited_until)))));

            return;
        }

        if ($state->exists && ! $state->isConnected()) {
            $this->release(60);

            return;
        }

        $numberFree = Pacer::secondsUntilNumberFree($log->to, $now);

        if ($numberFree > 0) {
            $this->release($numberFree);

            return;
        }

        $wait = Pacer::secondsToWait($state, $now);

        if ($wait > 0) {
            Sleep::for($wait)->seconds();

            // A worker restart cuts the sleep short, and a Send test may have gone out meanwhile: read the gap again.
            $left = Pacer::secondsToWait(WahaStatus::current(), CarbonImmutable::now());

            if ($left > 0) {
                $this->release($left);

                return;
            }
        }

        $this->send($log, $provider, $registry);
    }

    /**
     * Held, or the job died outside the send. A day after it was queued it is no longer worth sending: it fails with the
     * last reason it waited for, or what the state says when it never reached WAHA.
     */
    public function failed(Throwable $exception): void
    {
        $log = NotificationLog::query()->find($this->logId);

        if (! self::isQueued($log)) {
            return;
        }

        if ($exception instanceof MaxAttemptsExceededException) {
            $error = $log->error ?? (WahaStatus::current()->reachable ? __('WhatsApp was disconnected.') : __('The WAHA server could not be reached for a day.'));
        } else {
            try {
                $secrets = self::secretsOf($log, app(NotificationRegistry::class));
            } catch (Throwable) {
                $secrets = [];
            }

            $error = Redactor::scrub($exception->getMessage(), $secrets);
        }

        self::finish($log, ['status' => NotificationStatus::Failed, 'error' => mb_substr($error, 0, 500)]);
    }

    private function send(NotificationLog $log, WahaWhatsApp $provider, NotificationRegistry $registry): void
    {
        try {
            $files = MessageDocuments::for($log);
            $note = MessageDocuments::missing($log) ? __('PDF not attached: the document was removed.') : null;
        } catch (Throwable $exception) {
            $files = [];
            $note = __('PDF not attached: :reason', ['reason' => mb_substr(Redactor::scrub($exception->getMessage(), self::secretsOf($log, $registry)), 0, 400)]);
        }

        try {
            $result = $provider->send($log->toMessage($files));
        } catch (Throwable $exception) {
            $result = SendResult::failed($exception->getMessage(), retryable: true);
        }

        $now = CarbonImmutable::now();

        if ($result->held) {
            WahaStatus::current()->markHeld((string) $result->heldKind, $now, (int) $result->retryAfterSeconds);
            $log->update(['error' => mb_substr($result->reason, 0, 500)]);
            $this->release((int) $result->retryAfterSeconds);

            return;
        }

        $log->increment('attempts');

        if ($result->sent) {
            Pacer::recordSend($now);
            self::finish($log, [
                'status' => NotificationStatus::Sent,
                'provider_message_id' => mb_substr($result->providerMessageId, 0, 100),
                'sent_at' => $now,
                'error' => $note,
            ]);

            return;
        }

        $reason = mb_substr(Redactor::scrub($result->reason, self::secretsOf($log, $registry)), 0, 500);

        if ($result->retryable && $log->attempts < self::MAX_TRIES) {
            $log->update(['error' => $reason]);
            $this->release($result->retryAfterSeconds ?? SendNotification::BACKOFF[min($log->attempts, count(SendNotification::BACKOFF)) - 1]);

            return;
        }

        self::finish($log, ['status' => NotificationStatus::Failed, 'error' => $reason]);
    }
}
