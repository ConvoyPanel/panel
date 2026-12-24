<?php

namespace App\Console\Commands\Anchor;

use App\Jobs\Node\RefreshAnchorLivenessJob;
use App\Models\Node;
use App\Models\Relay;
use App\Support\Anchor\AnchorProtocol;
use App\Support\Jobs\JobQueue;
use Illuminate\Console\Command;

class PollAnchorLivenessCommand extends Command
{
    /**
     * @var string
     */
    protected $description = 'Probe Anchors whose heartbeat has gone stale and record the result.';

    /**
     * @var string
     */
    protected $signature = 'anchors:poll';

    public function handle(): int
    {
        $cutoff = now()->subMinutes(AnchorProtocol::STATUS_TTL_MINUTES);

        /*
         * Only installations that are enrolled but have stopped reporting are
         * worth probing: a fresh heartbeat already tells us everything a probe
         * would, and one that never enrolled has no secret we could trust.
         */
        $stale = Node::query()
            ->whereNotNull('agent_enrolled_at')
            ->where(fn ($query) => $query
                ->whereNull('agent_last_seen_at')
                ->orWhere('agent_last_seen_at', '<', $cutoff))
            ->get()
            ->concat(
                Relay::query()
                    ->whereNotNull('enrolled_at')
                    ->where(fn ($query) => $query
                        ->whereNull('last_seen_at')
                        ->orWhere('last_seen_at', '<', $cutoff))
                    ->get()
            );

        if ($stale->isEmpty()) {
            $this->info('No Anchors need probing.');

            return Command::SUCCESS;
        }

        $this->info("Queuing a probe for {$stale->count()} Anchors with a stale heartbeat.");

        $stale->each(fn (Node|Relay $installation) => RefreshAnchorLivenessJob::dispatch($installation)->onQueue(JobQueue::SYNC));

        return Command::SUCCESS;
    }
}
