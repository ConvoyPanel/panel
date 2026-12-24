<?php

namespace App\Jobs\Node;

use App\Models\Node;
use App\Services\Nodes\NodeVersionService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Records one node's Proxmox VE version and available updates. One job per
 * node, so an unreachable one's timeout holds up no other.
 */
class RefreshNodeVersionJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public function __construct(protected int $nodeId) {}

    public function handle(NodeVersionService $service): void
    {
        $node = Node::find($this->nodeId);

        if ($node !== null) {
            $service->refresh($node);
        }
    }
}
