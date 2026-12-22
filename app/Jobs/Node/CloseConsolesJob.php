<?php

namespace App\Jobs\Node;

use App\Models\Node;
use App\Services\Anchor\AnchorConsoleClient;
use App\Support\Anchor\AnchorConsoleProtocol;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/** Closes consoles on one node, retried for about half an hour in case its agent is away. */
class CloseConsolesJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 7;

    /** @var list<int> */
    public array $backoff = [5, 15, 60, 300, 600, 900];

    public int $timeout = 30;

    /** @param  array{subject?: string, session?: string, vm_id?: int}  $selector */
    public function __construct(
        public int $nodeId,
        public array $selector,
        public float $before,
    ) {}

    public function handle(AnchorConsoleClient $client): void
    {
        $node = Node::find($this->nodeId);

        if ($node?->anchorCan(AnchorConsoleProtocol::CLOSE_CAPABILITY)) {
            $client->close($node, $this->selector, $this->before);
        }
    }
}
