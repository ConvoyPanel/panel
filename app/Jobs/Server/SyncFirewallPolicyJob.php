<?php

namespace App\Jobs\Server;

use App\Jobs\Node\ReconcileFirewallPoliciesJob;
use App\Models\FirewallPolicy;
use App\Models\Node;
use App\Models\Server;
use App\Services\Servers\FirewallPolicyReconciler;
use App\Services\Servers\FirewallPolicyService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Puts a saved or deleted firewall policy into Proxmox.
 *
 * A saved policy's group is made in every cluster it reaches and updated in any
 * that still has it from before, so a server tagged there later doesn't get the
 * old rules. Then each node with servers it can reach is brought up to date
 * ({@see ReconcileFirewallPoliciesJob}). A deleted one's servers are synced
 * first, which takes its `GROUP` rows off them, and then its group is removed,
 * so no server is left pointing at a group that's gone.
 *
 * `serverIds` are the servers the change can reach: those in the policy's
 * scope before the change and after it.
 */
class SyncFirewallPolicyJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 290;

    /**
     * @param  list<int>  $serverIds
     */
    public function __construct(
        protected int $policyId,
        protected array $serverIds,
    ) {}

    public function handle(FirewallPolicyService $service, FirewallPolicyReconciler $reconciler): void
    {
        $policy = FirewallPolicy::find($this->policyId);

        if ($policy === null) {
            $this->removeDeleted($service);

            return;
        }

        $service->nodesInEveryCluster()->each(function (Node $node) use ($service, $policy): void {
            try {
                $service->syncGroup($policy, $node, create: $service->reachesClusterOf($policy, $node));
            } catch (Throwable $e) {
                // Tried again, and its error kept, when the nodes are brought up to date.
                Log::warning("Couldn't sync firewall policy {$policy->id} through node {$node->id}", ['error' => $e->getMessage()]);
            }
        });

        $nodeIds = Server::query()->whereKey($this->serverIds)->distinct()->pluck('node_id')->all();
        $reconciler->request($policy, $nodeIds);

        foreach ($nodeIds as $nodeId) {
            ReconcileFirewallPoliciesJob::dispatch($nodeId);
        }
    }

    private function removeDeleted(FirewallPolicyService $service): void
    {
        $group = FirewallPolicy::groupNameFor($this->policyId);

        foreach ($this->serverIds as $id) {
            try {
                if (($server = Server::query()->with('node')->find($id)) !== null) {
                    $service->syncServer($server);
                }
            } catch (Throwable $e) {
                Log::warning("Couldn't take firewall policy {$this->policyId} off server {$id}", ['error' => $e->getMessage()]);
            }
        }

        $service->nodesInEveryCluster()->each(function (Node $node) use ($service, $group): void {
            try {
                $service->deleteGroup($group, $node);
            } catch (Throwable $e) {
                Log::warning("Couldn't delete firewall group {$group} through node {$node->id}", ['error' => $e->getMessage()]);
            }
        });
    }
}
