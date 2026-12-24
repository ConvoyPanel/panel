<?php

namespace App\Data\Server\Placement;

use App\Enums\Server\PlacementProblem;
use App\Support\OpenApi\Unwrapped;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\DataCollection;

/**
 * Where the panel puts a new server. A part it couldn't settle is null, and `problem` says why.
 */
class ServerPlacementData extends Data
{
    public function __construct(
        /** Null when no node has the vCPUs and memory. */
        public ?int $nodeId,
        public ?int $storageId,
        public ?ServerNetworkData $network,
        /**
         * Every network on the node the server could go on, the bridges' own first.
         *
         * @var DataCollection<int, ServerNetworkData>
         */
        #[Unwrapped]
        #[DataCollectionOf(ServerNetworkData::class)]
        public DataCollection $networks,
        public ?PlacementProblem $problem,
        /** The problem in words. */
        public ?string $message,
    ) {}

    public function isComplete(): bool
    {
        return $this->nodeId !== null && $this->problem === null;
    }
}
