<?php

namespace App\Data\Admin\NodeChanges;

use App\Services\Nodes\NodeComparisonService;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\DataCollection;

/**
 * How the servers in Convoy differ from the VMs on the nodes. {@see NodeComparisonService}
 */
class NodeComparisonData extends Data
{
    public function __construct(
        /** @var DataCollection<int, UncheckedNodeData> */
        public DataCollection $uncheckedNodes,
        /** @var DataCollection<int, ComparedServerData> */
        public DataCollection $missing,
        /** @var DataCollection<int, ComparedGuestData> */
        public DataCollection $unmanaged,
        /** @var DataCollection<int, ComparedServerData> */
        public DataCollection $changing,
    ) {}
}
