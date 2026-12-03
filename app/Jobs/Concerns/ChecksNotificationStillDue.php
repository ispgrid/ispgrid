<?php

namespace App\Jobs\Concerns;

use App\Enums\NotificationStatus;
use App\Models\Account;
use App\Models\NotificationLog;
use App\Models\NotificationProvider;
use App\Notifications\Contracts\Provider;
use App\Notifications\NotificationRegistry;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;

/**
 * What both send jobs check right before a send: a message queued a while ago may no longer be wanted.
 */
trait ChecksNotificationStillDue
{
    /**
     * Why the message must not go out any more, or null when it still should.
     */
    protected static function stopReason(NotificationLog $log, NotificationRegistry $registry): ?string
    {
        // A customer message (not a test) stops when its rule is switched off or deleted, even mid-retry.
        if ($log->once_key !== null && ($log->rule === null || $log->rule->trashed() || ! $log->rule->enabled)) {
            return __('The rule is switched off or deleted.');
        }

        // Checked again at send time: the customer may have been deleted, or switched reminders off, since it was queued.
        if ($log->once_key !== null && $log->account_id !== null) {
            $account = Account::withTrashed()->find($log->account_id);
            $trigger = $registry->trigger($log->rule->trigger);

            if ($account === null || $account->trashed()) {
                return __('The customer was deleted.');
            }

            if ($account->notifications_off && $trigger !== null && $trigger::scheduled()) {
                return __('The customer has reminders switched off.');
            }
        }

        // A password message whose password is gone would send the mask in its place.
        if ($log->has_secret && $log->getRawOriginal('secret') === null) {
            return __('The password was no longer held, so the message was not sent.');
        }

        return null;
    }

    /**
     * The message's provider with its saved settings, or null when it is switched off.
     */
    protected static function providerFor(NotificationLog $log, NotificationRegistry $registry): ?Provider
    {
        $config = NotificationProvider::query()->where('provider', $log->provider)->first();

        return $config?->enabled ? $registry->makeProvider($log->provider, $config->settings ?? []) : null;
    }

    /**
     * A final status: the held password is not needed any more.
     *
     * @param  array<string, mixed>  $attributes
     */
    protected static function finish(NotificationLog $log, array $attributes): void
    {
        $log->update([...$attributes, 'secret' => null]);
    }

    /**
     * @return list<string>
     */
    protected static function heldSecret(NotificationLog $log): array
    {
        $encrypted = $log->getRawOriginal('secret');

        if ($encrypted === null) {
            return [];
        }

        try {
            return [Crypt::decryptString($encrypted)];
        } catch (DecryptException) {
            return [];
        }
    }

    /**
     * @return list<string> the provider's secrets and the message's password, to scrub from any stored text
     */
    protected static function secretsOf(NotificationLog $log, NotificationRegistry $registry): array
    {
        return [...$registry->secretValues($log->provider, NotificationProvider::settingsFor($log->provider)), ...self::heldSecret($log)];
    }

    protected static function isQueued(?NotificationLog $log): bool
    {
        return $log !== null && $log->status === NotificationStatus::Queued;
    }
}
