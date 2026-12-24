<?php

namespace App\Http\Controllers\Admin\Nodes;

use App\Data\Node\Connectivity\NodeConnectivityData;
use App\Enums\Audit\AuditEvent;
use App\Facades\Audit;
use App\Http\Requests\Admin\Nodes\UpdateNodeConnectivityRequest;
use App\Jobs\Node\PollNodeStatusJob;
use App\Models\Node;
use App\Services\Nodes\NodeConnectivityService;

class NodeConnectivityController
{
    public function __construct(private NodeConnectivityService $connectivity) {}

    public function show(Node $node): NodeConnectivityData
    {
        return $this->connectivity->describe($node);
    }

    public function update(UpdateNodeConnectivityRequest $request, Node $node): NodeConnectivityData
    {
        $node->fill(array_map(
            // An emptied field means "use the default", which is null.
            fn (mixed $value) => $value === '' ? null : $value,
            $request->validated(),
        ))->save();

        if ($node->wasChanged('agent_public_url')) {
            PollNodeStatusJob::dispatch($node->id);
        }

        Audit::record(
            AuditEvent::ADMIN_NODE_UPDATED,
            subject: $node,
            properties: ['name' => $node->name, 'changed' => $node->getChangedAttributeNames()],
        );

        return $this->connectivity->describe($node->refresh());
    }
}
