<?php

namespace App\Http\Controllers\Admin\Nodes;

use App\Data\Node\NodeVmidsData;
use App\Enums\Audit\AuditEvent;
use App\Facades\Audit;
use App\Http\Requests\Admin\Nodes\UpdateNodeVmidsRequest;
use App\Models\Node;
use App\Services\Servers\VmidAllocator;
use Illuminate\Support\Arr;

class NodeVmidController
{
    public function __construct(private VmidAllocator $vmids) {}

    public function show(Node $node): NodeVmidsData
    {
        return NodeVmidsData::fromScope($node, $this->vmids->scopeRow($node));
    }

    /**
     * Sets the range for the node's whole scope: on a clustered node, every
     * node in the cluster.
     */
    public function update(UpdateNodeVmidsRequest $request, Node $node): NodeVmidsData
    {
        $scope = $this->vmids->setRange($node, $request->validated('range_start'), $request->validated('range_end'));

        if ($scope->wasChanged()) {
            Audit::record(
                AuditEvent::ADMIN_NODE_UPDATED,
                subject: $node,
                properties: [
                    'name' => $node->name,
                    'changed' => array_keys(Arr::except($scope->getChanges(), ['updated_at'])),
                ],
            );
        }

        return NodeVmidsData::fromScope($node, $scope);
    }
}
