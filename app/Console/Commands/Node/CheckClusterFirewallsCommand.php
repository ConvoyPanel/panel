<?php

namespace App\Console\Commands\Node;

use App\Jobs\Node\RefreshClusterFirewallJob;
use App\Models\Cluster;
use App\Support\Jobs\JobQueue;
use Illuminate\Console\Command;

class CheckClusterFirewallsCommand extends Command
{
    /**
     * @var string
     */
    protected $description = 'Record whether Proxmox enforces guest firewalls on each node.';

    /**
     * @var string
     */
    protected $signature = 'nodes:check-firewalls';

    public function handle(): int
    {
        Cluster::query()->whereHas('nodes')->each(
            fn (Cluster $cluster) => RefreshClusterFirewallJob::dispatch($cluster->id)->onQueue(JobQueue::SYNC),
        );

        return Command::SUCCESS;
    }
}
