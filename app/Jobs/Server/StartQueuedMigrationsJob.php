<?php

namespace App\Jobs\Server;

use App\Jobs\Middleware\ExpiringWithoutOverlapping;
use App\Jobs\Middleware\SkipWhileNodeChangesPaused;
use App\Services\Servers\MigrationQueueService;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Starts the next server of each queue. Queued when one is added and when a
 * migration is over; the scheduler queues it every minute for a server that was
 * busy at its turn.
 */
class StartQueuedMigrationsJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /** Longer than the calls to both nodes take that decide whether a server can move. */
    public int $timeout = 300;

    public int $uniqueFor = 600;

    /** @return array<int, object> */
    public function middleware(): array
    {
        return [
            new SkipWhileNodeChangesPaused,
            (new ExpiringWithoutOverlapping('queued-migrations', $this->timeout))->dontRelease(),
        ];
    }

    public function handle(MigrationQueueService $queue): void
    {
        $queue->advance();
    }
}
