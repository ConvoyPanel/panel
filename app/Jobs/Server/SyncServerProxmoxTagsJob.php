<?php

namespace App\Jobs\Server;

use App\Jobs\Middleware\ExpiringWithoutOverlapping;
use App\Jobs\Middleware\LeaveReplacedGuest;
use App\Jobs\Middleware\SkipIfNodeIsDown;
use App\Jobs\Middleware\SkipWhileNodeChangesPaused;
use App\Models\Server;
use App\Services\Servers\ServerTagService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Copies one server's tags to its guest in Proxmox.
 *
 * Unique until it starts, so a burst of changes queues one copy, and a change
 * made while it runs queues another, which waits for the first to finish.
 */
class SyncServerProxmoxTagsJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Waiting for the copy before it counts as a try, so there are more than the backoff needs. */
    public int $tries = 10;

    public int $maxExceptions = 3;

    public int $timeout = 60;

    /** @var list<int> */
    public array $backoff = [30, 120];

    public function __construct(protected int $serverId) {}

    public function uniqueId(): string
    {
        return (string) $this->serverId;
    }

    public function middleware(): array
    {
        return [
            new SkipWhileNodeChangesPaused,
            new LeaveReplacedGuest,
            new ExpiringWithoutOverlapping((string) $this->serverId, $this->timeout),
        ];
    }

    public function handle(ServerTagService $tags): void
    {
        $server = Server::query()->with('node')->find($this->serverId);

        // Without a guest there is nothing to tag: the build tags the one it makes. While its
        // node is away trying only waits for the timeout. The copy stays noted on the server,
        // and is made when the node is back.
        if ($server !== null && $server->hasGuest() && ! SkipIfNodeIsDown::isDown($server->node)) {
            $tags->syncToProxmox($server);
        }
    }
}
