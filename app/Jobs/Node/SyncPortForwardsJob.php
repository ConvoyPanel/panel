<?php

namespace App\Jobs\Node;

use App\Jobs\Middleware\ExpiringWithoutOverlapping;
use App\Jobs\Middleware\SkipIfNodeIsDown;
use App\Jobs\Middleware\SkipWhileNodeChangesPaused;
use App\Models\Node;
use App\Services\Nodes\PortForwardSyncService;
use DateTimeInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Pushes one node's port forwards to its agent. The push is the full set, so
 * two of these for the same node are interchangeable and a failed one is
 * corrected by the next, or by the scheduled sync.
 */
class SyncPortForwardsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * A job waiting on another sync for the same node is released, and each
     * release counts as an attempt, so the cap is on time and errors rather
     * than attempts.
     */
    public int $maxExceptions = 3;

    public int $backoff = 10;

    public int $timeout = 60;

    public function __construct(protected int $nodeId) {}

    public function retryUntil(): DateTimeInterface
    {
        return now()->addMinutes(5);
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [
            new SkipWhileNodeChangesPaused,
            new SkipIfNodeIsDown(Node::find($this->nodeId)),
            new ExpiringWithoutOverlapping("port-forwards:{$this->nodeId}", $this->timeout),
        ];
    }

    public function handle(PortForwardSyncService $service): void
    {
        $node = Node::find($this->nodeId);

        if (! $node) {
            return;
        }

        $service->sync($node);
    }
}
