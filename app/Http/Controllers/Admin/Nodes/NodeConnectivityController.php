<?php

namespace App\Http\Controllers\Admin\Nodes;

use App\Data\Node\Connectivity\NodeConnectivityData;
use App\Enums\Audit\AuditEvent;
use App\Exceptions\Http\RefusedException;
use App\Exceptions\Service\Anchor\AnchorRequestException;
use App\Facades\Audit;
use App\Http\Requests\Admin\Nodes\UpdateNodeConnectivityRequest;
use App\Jobs\Node\PollNodeStatusJob;
use App\Models\Node;
use App\Services\Anchor\AnchorCheckInService;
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

    /** Has the agent try the panel's settings, and its address, again. */
    public function retry(Node $node, AnchorCheckInService $checkIns): NodeConnectivityData
    {
        try {
            $checkIns->retry($node);
        } catch (AnchorRequestException $exception) {
            throw RefusedException::unavailable(
                'anchor_unreachable',
                __('The panel can’t reach Anchor on this node, so it couldn’t ask it to try again.'),
                $exception,
            );
        }

        return $this->connectivity->describe($node->refresh());
    }
}
