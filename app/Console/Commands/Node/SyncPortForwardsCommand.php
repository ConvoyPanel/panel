<?php

namespace App\Console\Commands\Node;

use App\Jobs\Middleware\SkipIfNodeIsDown;
use App\Jobs\Node\SyncPortForwardsJob;
use App\Models\Node;
use App\Support\Jobs\JobQueue;
use Illuminate\Console\Command;

class SyncPortForwardsCommand extends Command
{
    /**
     * @var string
     */
    protected $description = 'Push each node\'s port forwards to its agent where they have changed.';

    /**
     * @var string
     */
    protected $signature = 'nodes:sync-port-forwards';

    public function handle(): int
    {
        Node::query()->get()
            ->reject(SkipIfNodeIsDown::isDown(...))
            ->each(fn (Node $node) => SyncPortForwardsJob::dispatch($node->id)->onQueue(JobQueue::SYNC));

        return Command::SUCCESS;
    }
}
