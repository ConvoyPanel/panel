<?php

namespace App\Console\Commands\Node;

use App\Jobs\Node\SyncPortForwardsJob;
use App\Models\Node;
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
        Node::query()->each(fn (Node $node) => SyncPortForwardsJob::dispatch($node->id));

        return Command::SUCCESS;
    }
}
