<?php

namespace App\Data\Server\Bandwidth;

use App\Models\BandwidthPeriod;
use App\Models\Server;
use App\Support\OpenApi\Unwrapped;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\DataCollection;

/** A server's bandwidth, this month's and the months' before. */
class ServerBandwidthData extends Data
{
    public function __construct(
        public BandwidthUsageData $current,
        /**
         * The months that ended in the last two years, the newest first.
         *
         * @var DataCollection<int, BandwidthUsageData>
         */
        #[Unwrapped]
        public DataCollection $past,
    ) {}

    public static function fromModel(Server $server): self
    {
        return new self(
            current: BandwidthUsageData::current($server),
            past: BandwidthUsageData::collect(
                $server->bandwidthPeriods->map(fn (BandwidthPeriod $period) => BandwidthUsageData::finished($period)),
                DataCollection::class,
            )->withoutWrapping(),
        );
    }
}
