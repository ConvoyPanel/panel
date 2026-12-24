<?php

namespace App\Jobs\Node;

use App\Exceptions\Service\Anchor\AnchorRequestException;
use App\Jobs\Middleware\SkipWhileNodeChangesPaused;
use App\Models\NetworkInterface;
use App\Models\Node;
use App\Services\Anchor\AnchorCheckInService;
use App\Services\Nodes\NodeAccessService;
use App\Support\Anchor\AnchorProtocol;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Brings what a node's servers can reach on it up to date, and has its Anchor take it up right
 * away instead of with its next heartbeat. Runs after an admin changes it, and every quarter of
 * an hour, because servers get other nameservers and admins change the node's network.
 */
class ReconcileNodeAccessJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 290;

    /** Frees the lock of a job that was lost before it started. */
    public int $uniqueFor = 1800;

    /**
     * @param  ?int  $replaceNameserversOn  A network interface whose servers get other nameservers
     *                                      where they use the node's.
     */
    public function __construct(protected int $nodeId, protected ?int $replaceNameserversOn = null) {}

    public function uniqueId(): string
    {
        return $this->nodeId.':'.($this->replaceNameserversOn ?? '');
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new SkipWhileNodeChangesPaused];
    }

    public function handle(NodeAccessService $access, AnchorCheckInService $checkIns): void
    {
        $node = Node::find($this->nodeId);

        if ($node === null) {
            return;
        }

        try {
            $access->refresh($node);

            $interface = $this->replaceNameserversOn === null
                ? null
                : $node->networkInterfaces()->find($this->replaceNameserversOn);

            if ($interface instanceof NetworkInterface) {
                $access->replaceNameservers($interface->setRelation('node', $node));
            }

            $access->settle($node);
        } catch (Throwable $e) {
            Log::warning('Could not check what a node\'s servers can reach on it.', [
                'node_id' => $node->id,
                'error' => $e->getMessage(),
            ]);
        }

        if (! $node->anchorCan(AnchorProtocol::CHECK_IN_CAPABILITY)) {
            return;
        }

        try {
            // Anchor takes the settings up with the reply, and only says how that went the next time.
            for ($checkIn = 0; $checkIn < 2 && $access->isUnconfirmed($node); $checkIn++) {
                $checkIns->checkIn($node);
                $node->refresh();
            }
        } catch (AnchorRequestException $e) {
            // It gets them with its next heartbeat.
            Log::debug($e->getMessage());
        }
    }
}
