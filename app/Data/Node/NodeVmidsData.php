<?php

namespace App\Data\Node;

use App\Enums\Server\VmidScopeType;
use App\Models\Node;
use App\Models\VmidScope;
use Spatie\LaravelData\Data;

/**
 * Where a node's new servers get their VMIDs from: its cluster's sequence, or
 * its own when it's standalone.
 */
class NodeVmidsData extends Data
{
    public function __construct(
        public VmidScopeType $scope,
        /** The cluster whose nodes share the sequence, when the scope is a cluster. */
        public ?string $clusterName,
        public ?int $rangeStart,
        public ?int $rangeEnd,
        /** The lowest VMID the panel would try next. Null before it has handed one out. */
        public ?int $nextVmid,
    ) {}

    public static function fromScope(Node $node, VmidScope $scope): self
    {
        return new self(
            scope: $scope->scope_type,
            clusterName: $scope->scope_type === VmidScopeType::CLUSTER ? $node->cluster?->name : null,
            rangeStart: $scope->range_start,
            rangeEnd: $scope->range_end,
            nextVmid: $scope->next_vmid,
        );
    }
}
