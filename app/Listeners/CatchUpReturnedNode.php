<?php

namespace App\Listeners;

use App\Events\Node\NodeCameBack;
use App\Jobs\Node\ReconcileFirewallPoliciesJob;
use App\Jobs\Node\ReconcileNodeAccessJob;
use App\Services\Servers\ServerTagService;

/** Sends a node what changed for its servers while it was unreachable. */
class CatchUpReturnedNode
{
    public function __construct(private ServerTagService $tags) {}

    public function handle(NodeCameBack $event): void
    {
        ReconcileFirewallPoliciesJob::dispatch($event->node->id);
        ReconcileNodeAccessJob::dispatch($event->node->id);
        $this->tags->retryPending($event->node);
    }
}
