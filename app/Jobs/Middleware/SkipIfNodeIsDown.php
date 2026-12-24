<?php

namespace App\Jobs\Middleware;

use App\Enums\Node\NodeStatus;
use App\Exceptions\Service\Anchor\AnchorRequestException;
use App\Models\Node;
use App\Services\Nodes\NodeReachability;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Drops a scheduled job for a node that isn't answering.
 *
 * For work that is queued again in a few minutes anyway: waiting for a node
 * that is off only fills the queue, and a failed job says nothing the node's
 * status doesn't. Not for a job someone is waiting for.
 */
class SkipIfNodeIsDown
{
    public function __construct(private ?Node $node) {}

    /** @param  object  $job  a job using {@see InteractsWithQueue} */
    public function handle(object $job, Closure $next): void
    {
        if ($this->node !== null && self::isDown($this->node)) {
            return;
        }

        try {
            $next($job);
        } catch (ConnectionException) {
            // It stopped answering after the job was queued.
        } catch (AnchorRequestException $exception) {
            if (! $exception->getPrevious() instanceof ConnectionException) {
                throw $exception;
            }
        }
    }

    /** Down by the last calls to it, or by the last status poll. */
    public static function isDown(Node $node): bool
    {
        return $node->currentStatus() === NodeStatus::UNREACHABLE || app(NodeReachability::class)->isDown($node);
    }
}
