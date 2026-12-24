<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What a server used between two resets of its bandwidth. Written at the reset; the period that is
 * running is on the server itself.
 *
 * @property int $id
 * @property int $server_id
 * @property CarbonImmutable $started_at
 * @property CarbonImmutable $ended_at
 * @property int $usage Bytes.
 * @property int $limit Bytes, or -1 for unlimited: what it was when the period ended.
 * @property Server $server
 */
class BandwidthPeriod extends Model
{
    use MassPrunable;

    public const RETENTION_YEARS = 2;

    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'started_at' => 'immutable_datetime',
            'ended_at' => 'immutable_datetime',
            'usage' => 'integer',
            'limit' => 'integer',
        ];
    }

    /** @return BelongsTo<Server, $this> */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    /** @return Builder<self> */
    public function prunable(): Builder
    {
        return self::query()->where('ended_at', '<', now()->subYears(self::RETENTION_YEARS));
    }
}
