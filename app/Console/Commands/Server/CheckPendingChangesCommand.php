<?php

namespace App\Console\Commands\Server;

use App\Jobs\Middleware\SkipIfNodeIsDown;
use App\Jobs\Server\CheckPendingChangesJob;
use App\Models\Server;
use App\Support\Jobs\JobQueue;
use Illuminate\Console\Command;

/**
 * A server somebody has open is looked at as they go. This is for the ones nobody has.
 */
class CheckPendingChangesCommand extends Command
{
    protected $signature = 'servers:check-pending-changes';

    protected $description = 'Look for restarts of the servers with changes that wait for one.';

    public function handle(): int
    {
        Server::query()
            ->whereNotNull('pending_changes')
            ->with('node')
            ->lazyById()
            ->reject(fn (Server $server): bool => SkipIfNodeIsDown::isDown($server->node))
            ->each(fn (Server $server) => CheckPendingChangesJob::dispatch($server)->onQueue(JobQueue::SYNC));

        return self::SUCCESS;
    }
}
