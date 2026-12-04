<?php

namespace App\Notifications\Waha;

use App\Models\WahaStatus;
use App\Notifications\OperatorAlerts;
use App\Notifications\Providers\WahaWhatsApp;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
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

    /** The status kept when WAHA answers 401 or 403: the panel's API key is wrong, WAHA itself is fine. */
    public const KEY_REFUSED = 'KEY_REFUSED';

    /**
     * Reads the session from WAHA and keeps the state: the minute check and the connection page. A session WAHA does
     * not have (404, a fresh WAHA) reads as stopped, so the operator can start it. Returns the reading when there is one.
     *
     * @return ?array<string, mixed>
     */
    public static function read(WahaClient $client, CarbonImmutable $now): ?array
    {
        try {
            $response = $client->session();
        } catch (ConnectionException) {
            self::unreachable($now);

            return null;
        }

        $session = $response->successful() && is_array($response->json()) ? $response->json() : match (true) {
            $response->notFound() => ['status' => 'STOPPED'],
            in_array($response->status(), [401, 403], true) => ['status' => self::KEY_REFUSED],
            default => null,
        };

        if ($session === null) {
            self::unreachable($now);

            return null;
        }

        self::apply($session, $now);

        return $session;
    }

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
            self::alertLimited($state);
        }

        self::alert($state, $now);
    }

    /**
     * Tells the operator WhatsApp has started limiting new chats on the number.
     */
    public static function alertLimited(WahaStatus $state): void
    {
        OperatorAlerts::send(OperatorAlerts::WHATSAPP_LIMITED, __('WhatsApp limited new chats until :time. Reminders wait; do not restart or log out the session.', [
            'time' => $state->limited_until?->format('d M H:i'),
        ]));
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
     * Points the session's webhook at the panel with a key made here, making and starting the session when WAHA has
     * none. WAHA restarts a running session to change its config, so a session that already has the webhook is left
     * alone, the operator's own webhooks and settings are kept, and nothing changes while WhatsApp limits the number.
     * False when WAHA did not take it; the minute check still notices a disconnect then.
     */
    public static function register(WahaWhatsApp $provider): bool
    {
        try {
            $state = WahaStatus::current();

            if (($state->webhook_secret ?? '') === '') {
                $state->fill(['webhook_secret' => Str::random(48)])->save();
            }

            $client = $provider->client();
            $hook = ['url' => route('waha.webhook'), 'events' => ['session.status'], 'hmac' => ['key' => (string) $state->webhook_secret]];
            $session = $client->session();

            if ($session->notFound()) {
                return $client->create(['webhooks' => [$hook]])->successful();
            }

            if (! $session->successful()) {
                return false;
            }

            $config = is_array($session->json('config')) ? $session->json('config') : [];
            $webhooks = array_values(array_filter(is_array($config['webhooks'] ?? null) ? $config['webhooks'] : [], is_array(...)));
            $ours = array_values(array_filter($webhooks, fn (array $webhook): bool => ($webhook['url'] ?? null) === $hook['url']));

            if ($ours !== [] && in_array($ours[0]['hmac']['key'] ?? null, [null, $hook['hmac']['key']], true)) {
                return true;
            }

            if ($state->isLimited(CarbonImmutable::now())) {
                return false;
            }

            $others = array_values(array_filter($webhooks, fn (array $webhook): bool => ($webhook['url'] ?? null) !== $hook['url']));

            return $client->updateConfig([...$config, 'webhooks' => [...$others, $hook]])->successful();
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
                ? __('WhatsApp is disconnected (:status). Messages are waiting. Reconnect: :url', ['status' => $state->status ?? '?', 'url' => route('waha.connection')])
                : __('WhatsApp is disconnected: the panel cannot reach the WAHA server. Messages are waiting.'));
            $state->fill(['alerted_down' => true])->save();
        }

        if (! $down && $state->alerted_down) {
            OperatorAlerts::send(OperatorAlerts::WHATSAPP_UP, __('WhatsApp is connected again. Waiting messages are going out.'));
            $state->fill(['alerted_down' => false])->save();
        }
    }
}
