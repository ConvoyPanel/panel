<?php

namespace App\Console\Commands\Node;

use App\Jobs\Middleware\SkipIfNodeIsDown;
use App\Jobs\Node\ReconcileFirewallPoliciesJob;
use App\Jobs\Node\ReconcileNodeAccessJob;
use App\Models\Node;
use App\Services\Servers\ServerTagService;
use App\Support\Jobs\JobQueue;
use Illuminate\Console\Command;

class CatchUpNodesCommand extends Command
{
    /**
     * @var string
     */
    protected $description = 'Send every node the firewall policies and server tags it misses, and check what its servers can reach on it.';

    /**
     * @var string
     */
    protected $signature = 'nodes:catch-up';

    public function handle(ServerTagService $tags): int
    {
        Node::query()
            ->get()
            ->reject(SkipIfNodeIsDown::isDown(...))
            ->each(function (Node $node) use ($tags): void {
                ReconcileFirewallPoliciesJob::dispatch($node->id)->onQueue(JobQueue::SYNC);
                ReconcileNodeAccessJob::dispatch($node->id)->onQueue(JobQueue::SYNC);
                $tags->retryPending($node);
            });

        return Command::SUCCESS;
    }
}
