<?php

namespace App\Console\Commands\Server;

use App\Jobs\Middleware\SkipIfNodeIsDown;
use App\Jobs\Node\SyncServerUsagesJob;
use App\Models\Node;
use App\Support\Jobs\JobQueue;
use Illuminate\Console\Command;
use Illuminate\Console\View\Components\Task;

class UpdateUsagesCommand extends Command
{
    /**
     * @var string
     */
    protected $description = 'Sync the usages of all the servers.';

    /**
     * @var string
     */
    protected $signature = 'servers:sync-usages';

    /**
     * Handle command execution.
     */
    public function handle(): int
    {
        $this->info('Queuing usage sync.');

        $nodes = Node::all()->reject(SkipIfNodeIsDown::isDown(...));

        $nodes->each(function (Node $node): void {
            (new Task($this->output))->render("Node {$node->fqdn}", function () use ($node) {
                SyncServerUsagesJob::dispatch($node->id)->onQueue(JobQueue::SYNC);

                return true;
            });
        });

        return Command::SUCCESS;
    }
}
