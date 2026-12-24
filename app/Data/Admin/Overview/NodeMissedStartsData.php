<?php

namespace App\Data\Admin\Overview;

use App\Support\OpenApi\Unwrapped;
use Carbon\CarbonImmutable;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\DataCollection;

/** The servers that didn't come back when a node restarted. */
class NodeMissedStartsData extends Data
{
    public function __construct(
        public int $nodeId,
        public string $nodeName,
        public CarbonImmutable $restartedAt,
        /** @var DataCollection<int, MissedStartData> $servers */
        #[Unwrapped]
        public DataCollection $servers,
    ) {}
}
