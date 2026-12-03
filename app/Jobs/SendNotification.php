<?php

namespace App\Jobs;

use App\Enums\NotificationStatus;
use App\Jobs\Concerns\ChecksNotificationStillDue;
use App\Models\NotificationLog;
use App\Notifications\MessageDocuments;
use App\Notifications\NotificationRegistry;
use App\Notifications\Redactor;
use App\Notifications\SendResult;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Sends one notification_log row through its provider. A retryable failure is tried again after the wait the
 * provider asked for, else after 1, 5, 15 and 60 minutes; the fifth failure is final. Any error text is stored
 * with the provider's secrets and the message's password taken out. A held password is emptied once the row is
 * final (Sent or Failed).
 */
class SendNotification implements ShouldQueue
{
    use ChecksNotificationStillDue, Queueable;

    public const BACKOFF = [60, 300, 900, 3600];

    public int $tries = 5;

    public int $timeout = 60;

    /**
     * On its own queue, so a slow provider never holds up Disconnect-Requests on the default one.
     */
    public function __construct(public int $logId)
    {
        $this->onQueue('notifications');
    }

    public function handle(NotificationRegistry $registry): void
    {
        $log = NotificationLog::query()->find($this->logId);

        if (! self::isQueued($log)) {
            return;
        }

        $stop = self::stopReason($log, $registry);

        if ($stop !== null) {
            self::finish($log, ['status' => NotificationStatus::Failed, 'error' => $stop]);

            return;
        }

        $provider = self::providerFor($log, $registry);

        if ($provider === null) {
            self::finish($log, ['status' => NotificationStatus::Failed, 'error' => __('The provider is switched off.')]);

            return;
        }

        $log->increment('attempts');

        try {
            $result = $provider->send($log->toMessage(MessageDocuments::for($log)));
        } catch (Throwable $exception) {
            $result = SendResult::failed($exception->getMessage(), retryable: true);
        }

        if ($result->sent) {
            self::finish($log, ['status' => NotificationStatus::Sent, 'provider_message_id' => $result->providerMessageId, 'sent_at' => now(), 'error' => null]);

            return;
        }

        $reason = mb_substr(Redactor::scrub($result->reason, self::secretsOf($log, $registry)), 0, 500);

        if ($result->retryable && $this->attempts() < $this->tries) {
            $log->update(['error' => $reason]);
            $this->release($result->retryAfterSeconds ?? self::BACKOFF[min($this->attempts(), count(self::BACKOFF)) - 1]);

            return;
        }

        self::finish($log, ['status' => NotificationStatus::Failed, 'error' => $reason]);
    }

    /**
     * The job died outside the send (a timeout, a database error, a key that no longer decrypts): the row must not
     * stay Queued, or it never gets a Retry button.
     */
    public function failed(Throwable $exception): void
    {
        $log = NotificationLog::query()->find($this->logId);

        if (! self::isQueued($log)) {
            return;
        }

        try {
            $secrets = self::secretsOf($log, app(NotificationRegistry::class));
        } catch (Throwable) {
            $secrets = [];
        }

        self::finish($log, ['status' => NotificationStatus::Failed, 'error' => mb_substr(Redactor::scrub($exception->getMessage(), $secrets), 0, 500)]);
    }
}
