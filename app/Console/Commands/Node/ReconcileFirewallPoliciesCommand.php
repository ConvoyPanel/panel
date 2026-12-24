<?php

namespace App\Console\Commands\Node;

use App\Enums\Node\NodeStatus;
use App\Jobs\Node\ReconcileFirewallPoliciesJob;
use App\Models\Node;
use Illuminate\Console\Command;

class ReconcileFirewallPoliciesCommand extends Command
{
    /**
     * @var string
     */
    protected $description = 'Put the firewall policies back on every node that misses any.';

    /**
     * @var string
     */
    protected $signature = 'nodes:reconcile-firewall-policies';

    public function handle(): int
    {
        Node::query()
            ->get()
            ->filter(fn (Node $node) => $node->currentStatus() === NodeStatus::ONLINE)
            ->each(fn (Node $node) => ReconcileFirewallPoliciesJob::dispatch($node->id));

        return Command::SUCCESS;
    }
}
