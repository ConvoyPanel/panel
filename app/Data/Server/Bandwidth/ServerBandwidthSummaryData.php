<?php

namespace App\Data\Server\Bandwidth;

use App\Models\Server;
use Spatie\LaravelData\Data;

/** One server in the list of what every server used. */
class ServerBandwidthSummaryData extends Data
{
    public function __construct(
        public int $id,
        public string $uuid,
        public ?string $externalId,
        public string $name,
        public int $userId,
        public BandwidthUsageData $current,
        /** The last month that ended. Null for a server whose first hasn't. */
        public ?BandwidthUsageData $previous,
    ) {}

    public static function fromModel(Server $server): self
    {
        $previous = $server->lastBandwidthPeriod;

        return new self(
            id: $server->id,
            uuid: $server->uuid,
            externalId: $server->external_id,
            name: $server->name,
            userId: $server->user_id,
            current: BandwidthUsageData::current($server),
            previous: $previous === null ? null : BandwidthUsageData::finished($previous),
        );
    }
}
