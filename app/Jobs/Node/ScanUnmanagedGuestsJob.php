<?php

namespace App\Jobs\Node;

use App\Jobs\Middleware\SkipIfNodeIsDown;
use App\Models\Node;
use App\Services\Nodes\UnmanagedGuestService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Reads the addresses of a node's VMs that aren't in the panel. Apart from the
 * poll, which has to finish within its minute and makes one request.
 */
class ScanUnmanagedGuestsJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $uniqueFor = 600;

    public function __construct(protected int $nodeId) {}

    public function uniqueId(): string
    {
        return (string) $this->nodeId;
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new SkipIfNodeIsDown(Node::find($this->nodeId))];
    }

    public function handle(UnmanagedGuestService $guests): void
    {
        $node = Node::find($this->nodeId);

        if ($node !== null) {
            $guests->scan($node);
        }
    }
}
