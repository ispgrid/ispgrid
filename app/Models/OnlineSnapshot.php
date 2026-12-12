<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\WithoutTimestamps;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * How many customers were online on one NAS at one moment (written every 5 minutes, kept 7 days).
 *
 * @property int $id
 * @property int $nas_id
 * @property CarbonImmutable $taken_at
 * @property int $online
 */
#[Fillable(['nas_id', 'taken_at', 'online'])]
#[WithoutTimestamps]
class OnlineSnapshot extends Model
{
    public const KEEP_DAYS = 7;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['taken_at' => 'immutable_datetime', 'online' => 'integer'];
    }

    /**
     * @return BelongsTo<Nas, $this>
     */
    public function nas(): BelongsTo
    {
        return $this->belongsTo(Nas::class)->withTrashed();
    }
}
