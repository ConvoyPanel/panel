<?php

namespace App\Data\Admin\NodeChanges;

use App\Services\Nodes\NodeComparisonService;
use App\Support\OpenApi\Unwrapped;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\DataCollection;

/**
 * How the servers in Convoy differ from the VMs on the nodes. {@see NodeComparisonService}
 *
 * The collections are built `->withoutWrapping()`, or each would come in a `data` of its own.
 */
class NodeComparisonData extends Data
{
    public function __construct(
        /** @var DataCollection<int, UncheckedNodeData> */
        #[Unwrapped]
        public DataCollection $uncheckedNodes,
        /** @var DataCollection<int, ComparedServerData> */
        #[Unwrapped]
        public DataCollection $missing,
        /** @var DataCollection<int, ComparedGuestData> */
        #[Unwrapped]
        public DataCollection $unmanaged,
        /** @var DataCollection<int, ComparedServerData> */
        #[Unwrapped]
        public DataCollection $changing,
    ) {}
}
