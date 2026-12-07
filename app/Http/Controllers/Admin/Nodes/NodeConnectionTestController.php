<?php

namespace App\Http\Controllers\Admin\Nodes;

use App\Http\Requests\Admin\Nodes\TestNodeConnectionRequest;
use App\Models\Node;
use App\Services\Nodes\NodeConnectionTestService;

class NodeConnectionTestController
{
    public function __construct(private NodeConnectionTestService $service) {}

    /**
     * Tries the edited address and TLS setting on an unsaved copy of the node,
     * through its agent, before they are saved.
     */
    public function __invoke(TestNodeConnectionRequest $request, Node $node)
    {
        $node = $node->replicate();
        $node->fill($request->validated());

        return $this->service->handle($node);
    }
}
