<?php

namespace App\Console\Commands\Anchor;

use App\Jobs\Node\CheckInAnchorJob;
use App\Models\Node;
use App\Models\Relay;
use App\Support\Anchor\AnchorProtocol;
use App\Support\Jobs\JobQueue;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class CheckInAnchorsCommand extends Command
{
    /** Heartbeats come once a minute, so by now one is missing. */
    private const SILENT_MINUTES = 2;

    /** How long one that still finds no way to the panel is left alone. */
    private const PAUSE_MINUTES = 5;

    protected $signature = 'anchors:check-in';

    protected $description = 'Ask Anchors that stopped sending heartbeats to call the panel at its current address.';

    public function handle(): void
    {
        $cutoff = now()->subMinutes(self::SILENT_MINUTES);

        Node::query()->whereNotNull('agent_enrolled_at')->where('agent_last_heartbeat_at', '<', $cutoff)->get()
            ->concat(Relay::query()->whereNotNull('enrolled_at')->where('last_heartbeat_at', '<', $cutoff)->get())
            ->filter(fn (Node|Relay $anchor) => $anchor->anchorCan(AnchorProtocol::CHECK_IN_CAPABILITY))
            ->filter(fn (Node|Relay $anchor) => Cache::add(
                "anchor:{$anchor->anchorUuid()}:check-in",
                true,
                now()->addMinutes(self::PAUSE_MINUTES),
            ))
            ->each(fn (Node|Relay $anchor) => CheckInAnchorJob::dispatch($anchor)->onQueue(JobQueue::SYNC));
    }
}
