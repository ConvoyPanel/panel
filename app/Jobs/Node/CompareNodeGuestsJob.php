<?php

namespace App\Jobs\Node;

use App\Models\Node;
use App\Models\Server;
use App\Services\Nodes\NodeComparisonService;
use App\Services\Servers\GuestIdentityService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * After a restore of the panel, looks at each VM on one node to see whether it's still the VM of the
 * server that has its VMID. Proxmox gives a free VMID to the next VM, so a server that was deleted
 * after the backup was made can point at somebody else's. Those servers get flagged.
 */
class CompareNodeGuestsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 290;

    public function __construct(protected int $nodeId) {}

    public function handle(GuestIdentityService $identity, NodeComparisonService $comparison): void
    {
        $node = Node::find($this->nodeId);

        if ($node === null) {
            return;
        }

        foreach ($node->servers()->get()->filter(fn (Server $server): bool => $server->hasGuest()) as $server) {
            try {
                $identity->check($server->setRelation('node', $node));
            } catch (RequestException) {
                continue;
            } catch (ConnectionException) {
                $comparison->forgetComparison($node);

                return;
            }
        }

        $comparison->markCompared($node);
    }
}
