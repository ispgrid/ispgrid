<?php

namespace App\Models;

use App\Notifications\Providers\WahaWhatsApp;
use App\Notifications\Waha\SessionState;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * The one WhatsApp session's state, as WAHA last told the panel (webhook or the minute check), and when the panel
 * last sent through it. One row; current() gives an unsaved one before the first reading.
 *
 * @property ?string $status
 * @property bool $reachable
 * @property ?CarbonImmutable $down_since
 * @property ?CarbonImmutable $limited_until
 * @property ?CarbonImmutable $last_sent_at
 * @property int $next_gap_seconds
 */
#[Fillable(['status', 'phone', 'push_name', 'reachable', 'down_since', 'limited_until', 'limited_kind', 'last_checked_at',
    'last_sent_at', 'next_gap_seconds', 'webhook_secret', 'alerted_down'])]
#[Hidden(['webhook_secret'])]
class WahaStatus extends Model
{
    protected $table = 'waha_status';

    protected $attributes = ['reachable' => true, 'next_gap_seconds' => 30, 'alerted_down' => false];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'reachable' => 'boolean',
            'down_since' => 'immutable_datetime',
            'limited_until' => 'immutable_datetime',
            'last_checked_at' => 'immutable_datetime',
            'last_sent_at' => 'immutable_datetime',
            'next_gap_seconds' => 'integer',
            'webhook_secret' => 'encrypted',
            'alerted_down' => 'boolean',
        ];
    }

    public static function current(): self
    {
        return self::query()->orderBy('id')->first() ?? (new self)->forceFill(['id' => 1]);
    }

    /**
     * The first reading can come from two places at once (the webhook, the minute check, a send): the second insert
     * of row 1 then writes onto the row the first made, so there is never a second row.
     */
    public function save(array $options = []): bool
    {
        try {
            return parent::save($options);
        } catch (UniqueConstraintViolationException $exception) {
            if ($this->exists) {
                throw $exception;
            }

            $this->exists = true;

            return parent::save($options);
        }
    }

    public function isConnected(): bool
    {
        return $this->reachable && $this->status === 'WORKING';
    }

    public function isLimited(CarbonImmutable $now): bool
    {
        return $this->limited_until !== null && $this->limited_until->greaterThan($now);
    }

    /**
     * The bar on top of every panel page while WAHA is on: red when WhatsApp has been down for two minutes, amber
     * while WhatsApp limits new chats. Only for staff who can fix it (manage-notification-providers).
     *
     * @return ?array{tone: 'danger'|'warning', text: string, link: ?string}
     */
    public static function bannerFor(?User $user, CarbonImmutable $now): ?array
    {
        if ($user === null || ! $user->can('manage-notification-providers') || ! in_array(WahaWhatsApp::key(), NotificationProvider::enabledKeys(), true)) {
            return null;
        }

        $state = self::current();

        if ($state->down_since !== null && $state->down_since->diffInSeconds($now) >= SessionState::DOWN_GRACE_SECONDS) {
            return [
                'tone' => 'danger',
                'text' => $state->reachable ? __('WhatsApp is disconnected. Messages are waiting.') : __('Cannot reach the WAHA server. Messages are waiting.'),
                'link' => __('Reconnect now'),
            ];
        }

        if ($state->isLimited($now)) {
            return ['tone' => 'warning', 'text' => __('WhatsApp limited new chats until :time.', ['time' => $state->limited_until?->format('d M H:i')]), 'link' => null];
        }

        return null;
    }

    /**
     * The state in a few words, for the providers and connection pages.
     */
    public function label(): string
    {
        if (! $this->exists) {
            return __('Not checked yet');
        }

        if (! $this->reachable) {
            return __('Cannot reach the WAHA server.');
        }

        return match ($this->status) {
            'WORKING' => $this->phone === null ? __('Connected') : __('Connected as :phone', ['phone' => $this->phone]),
            'SCAN_QR_CODE' => __('Waiting for the QR code to be scanned'),
            'STARTING' => __('Starting'),
            'STOPPED' => __('Stopped'),
            'FAILED' => __('Failed'),
            SessionState::KEY_REFUSED => __('WAHA refused the API key.'),
            null => __('Not checked yet'),
            default => $this->status,
        };
    }

    /**
     * What a held send says about the session, until the next webhook or minute check reads the real state:
     * unreachable, disconnected (status unknown), or limited until the wait WAHA's error implies. A send can be the
     * first to learn of a limit, so it alerts the operator like the minute check does.
     */
    public function markHeld(string $kind, CarbonImmutable $now, int $retryAfterSeconds): void
    {
        $wasLimited = $this->isLimited($now);
        $changes = match ($kind) {
            WahaWhatsApp::HELD_UNREACHABLE => ['reachable' => false, 'down_since' => $this->down_since ?? $now],
            WahaWhatsApp::HELD_DISCONNECTED => ['status' => null, 'down_since' => $this->down_since ?? $now],
            WahaWhatsApp::HELD_TIMELOCK, WahaWhatsApp::HELD_CAPPING => [
                'limited_kind' => $kind,
                'limited_until' => $this->isLimited($now) && $this->limited_until->greaterThan($now->addSeconds($retryAfterSeconds))
                    ? $this->limited_until : $now->addSeconds($retryAfterSeconds),
            ],
            default => [],
        };

        $this->fill($changes)->save();

        if (! $wasLimited && $this->isLimited($now)) {
            SessionState::alertLimited($this);
        }
    }
}
