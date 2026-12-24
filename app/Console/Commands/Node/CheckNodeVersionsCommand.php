<?php

namespace App\Console\Commands\Node;

use App\Enums\Node\NodeStatus;
use App\Jobs\Node\RefreshNodeVersionJob;
use App\Models\Node;
use App\Support\Jobs\JobQueue;
use Illuminate\Console\Command;

class CheckNodeVersionsCommand extends Command
{
    /**
     * @var string
     */
    protected $description = 'Record the Proxmox VE version on each node and the updates it has.';

    /**
     * @var string
     */
    protected $signature = 'nodes:check-versions';

    public function handle(): int
    {
        // A node the status poll can't reach would only hold a worker for the
        // timeout. It is asked again once it answers.
        Node::query()
            ->where('status', NodeStatus::ONLINE)
            ->each(fn (Node $node) => RefreshNodeVersionJob::dispatch($node->id)->onQueue(JobQueue::SYNC));

        return Command::SUCCESS;
    }
}
