<?php

namespace App\Data\Server\Bandwidth;

use App\Models\BandwidthPeriod;
use App\Models\Server;
use Carbon\CarbonImmutable;
use Spatie\LaravelData\Data;

/** What a server used between two resets, in bytes. A limit of -1 is unlimited. */
class BandwidthUsageData extends Data
{
    public function __construct(
        public int $usage,
        public int $limit,
        public CarbonImmutable $from,
        public CarbonImmutable $to,
    ) {}

    public static function current(Server $server): self
    {
        return new self(
            usage: $server->bandwidth_usage ?? 0,
            limit: $server->bandwidth_limit,
            from: $server->bandwidthPeriodStart(),
            to: $server->bandwidthPeriodEnd(),
        );
    }

    public static function finished(BandwidthPeriod $period): self
    {
        return new self($period->usage, $period->limit, $period->started_at, $period->ended_at);
    }
}
