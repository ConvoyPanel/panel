<?php

namespace App\Jobs\Node;

use App\Jobs\Middleware\SkipWhileNodeChangesPaused;
use App\Models\Node;
use App\Services\Servers\FirewallPolicyReconciler;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Brings one node up to date with the firewall policies. Runs after a policy
 * changes, when a node comes back, and every quarter of an hour, which is also
 * when one that still fails after three tries gets the next.
 */
class ReconcileFirewallPoliciesJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 290;

    /** Frees the lock of a job that was lost before it started. */
    public int $uniqueFor = 1800;

    public function __construct(protected int $nodeId) {}

    public function uniqueId(): string
    {
        return (string) $this->nodeId;
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new SkipWhileNodeChangesPaused];
    }

    public function handle(FirewallPolicyReconciler $reconciler): void
    {
        $node = Node::find($this->nodeId);

        if ($node !== null && ! $reconciler->reconcile($node) && $this->attempts() < $this->tries) {
            $this->release(60);
        }
    }
}
