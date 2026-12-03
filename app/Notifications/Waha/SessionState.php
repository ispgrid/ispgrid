<?php

namespace App\Notifications\Waha;

use App\Models\WahaStatus;
use App\Notifications\OperatorAlerts;
use App\Notifications\Providers\WahaWhatsApp;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Throwable;

/**
 * Keeps WahaStatus in step with what WAHA says (its webhook, or the minute check) and tells the operator on
 * Telegram: disconnected for two minutes, connected again, WhatsApp limiting new chats. Never touches the session
 * itself: restarting or logging out because of a limit makes WhatsApp's view of the number worse.
 */
final class SessionState
{
    /** A blip shorter than this shows no red bar and sends no alert. */
    public const DOWN_GRACE_SECONDS = 120;

    /**
     * A reading of the session: GET /api/sessions/{name}, or a session.status event's payload with the event's "me".
     *
     * @param  array<string, mixed>  $session
     */
    public static function apply(array $session, CarbonImmutable $now): void
    {
        $state = WahaStatus::current();
        $wasLimited = $state->isLimited($now);
        $status = is_string($session['status'] ?? null) ? $session['status'] : null;
        $changes = ['status' => $status, 'reachable' => true, 'last_checked_at' => $now];

        if (is_array($session['me'] ?? null)) {
            $id = (string) ($session['me']['id'] ?? '');
            $changes['phone'] = $id === '' ? null : '+'.Str::before($id, '@');
            $changes['push_name'] = mb_substr((string) ($session['me']['pushName'] ?? ''), 0, 100) ?: null;
        }

        $changes['down_since'] = $status === 'WORKING' ? null : ($state->down_since ?? $now);
        $changes = [...$changes, ...self::limits($session, $now)];

        $state->fill($changes)->save();

        if (! $wasLimited && $state->isLimited($now)) {
            OperatorAlerts::send(OperatorAlerts::WHATSAPP_LIMITED, __('WhatsApp limited new chats until :time. Reminders wait; do not restart or log out the session.', [
                'time' => $state->limited_until?->format('d M H:i'),
            ]));
        }

        self::alert($state, $now);
    }

    /**
     * WAHA did not answer (connection refused, a timeout, a server error).
     */
    public static function unreachable(CarbonImmutable $now): void
    {
        $state = WahaStatus::current();
        $state->fill(['reachable' => false, 'down_since' => $state->down_since ?? $now, 'last_checked_at' => $now])->save();

        self::alert($state, $now);
    }

    /**
     * Points the session's webhook at the panel with a key made here. False when WAHA did not take it; the minute
     * check still notices a disconnect then.
     */
    public static function register(WahaWhatsApp $provider): bool
    {
        try {
            $state = WahaStatus::current();

            if (($state->webhook_secret ?? '') === '') {
                $state->fill(['webhook_secret' => Str::random(48)])->save();
            }

            return $provider->client()->configureWebhook(route('waha.webhook'), (string) $state->webhook_secret)->successful();
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * A timelock (WhatsApp refuses new chats for a while) or capping (too many new chats this cycle), when the
     * reading says. Fields the reading does not carry are left as they were.
     *
     * @param  array<string, mixed>  $session
     * @return array<string, mixed>
     */
    private static function limits(array $session, CarbonImmutable $now): array
    {
        $timelock = is_array($session['timelock'] ?? null) ? $session['timelock'] : null;
        $capping = is_array($session['capping'] ?? null) ? $session['capping'] : null;

        if ($timelock !== null && ($timelock['isActive'] ?? false) === true) {
            return ['limited_kind' => WahaWhatsApp::HELD_TIMELOCK, 'limited_until' => self::time($timelock['timeEnforcementEnds'] ?? null) ?? $now->addMinutes(15)];
        }

        if ($capping !== null && ($capping['cappingStatus'] ?? null) === 'CAPPED') {
            return ['limited_kind' => WahaWhatsApp::HELD_CAPPING, 'limited_until' => self::time($capping['cycleEnd'] ?? null) ?? $now->addMinutes(15)];
        }

        return $timelock !== null || $capping !== null ? ['limited_kind' => null, 'limited_until' => null] : [];
    }

    private static function time(mixed $value): ?CarbonImmutable
    {
        try {
            return match (true) {
                is_int($value) => CarbonImmutable::createFromTimestamp($value > 9_999_999_999 ? intdiv($value, 1000) : $value, (string) config('app.timezone')),
                is_string($value) && $value !== '' => CarbonImmutable::parse($value)->setTimezone((string) config('app.timezone')),
                default => null,
            };
        } catch (Throwable) {
            return null;
        }
    }

    private static function alert(WahaStatus $state, CarbonImmutable $now): void
    {
        $down = $state->down_since !== null;

        if ($down && ! $state->alerted_down && $state->down_since->diffInSeconds($now) >= self::DOWN_GRACE_SECONDS) {
            OperatorAlerts::send(OperatorAlerts::WHATSAPP_DOWN, $state->reachable
                ? __('WhatsApp is disconnected (:status). Messages are waiting. Reconnect: :url', ['status' => $state->status ?? '?', 'url' => url('notifications/whatsapp')])
                : __('WhatsApp is disconnected: the panel cannot reach the WAHA server. Messages are waiting.'));
            $state->fill(['alerted_down' => true])->save();
        }

        if (! $down && $state->alerted_down) {
            OperatorAlerts::send(OperatorAlerts::WHATSAPP_UP, __('WhatsApp is connected again. Waiting messages are going out.'));
            $state->fill(['alerted_down' => false])->save();
        }
    }
}
