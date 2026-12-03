<?php

namespace App\Models;

use App\Notifications\Providers\WahaWhatsApp;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;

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
        return self::query()->orderBy('id')->first() ?? new self;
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
     * What a held send says about the session, until the next webhook or minute check reads the real state:
     * unreachable, disconnected (status unknown), or limited until the wait WAHA's error implies.
     */
    public function markHeld(string $kind, CarbonImmutable $now, int $retryAfterSeconds): void
    {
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
    }
}
