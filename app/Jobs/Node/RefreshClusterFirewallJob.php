<?php

namespace App\Jobs\Node;

use App\Models\Cluster;
use App\Services\Nodes\ClusterFirewallService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Records whether one scope's datacenter firewall is on. One job per scope, so
 * an unreachable node's timeout holds up no other.
 */
class RefreshClusterFirewallJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public function __construct(protected int $clusterId) {}

    public function handle(ClusterFirewallService $service): void
    {
        $cluster = Cluster::find($this->clusterId);

        if ($cluster !== null) {
            $service->refresh($cluster);
        }
    }
}
