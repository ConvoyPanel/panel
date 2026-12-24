<?php

namespace App\Jobs\Middleware;

use App\Exceptions\Http\Node\NodeChangesPausedException;
use App\Services\Nodes\NodeChangePause;
use Closure;

/**
 * For a job that brings a node up to date and that polls, events or the scheduler queue. It ends
 * without having done anything, and without counting as failed, while {@see NodeChangePause} is on.
 * What it would have done is done after the pause: by {@see NodeChangePause::end()}, or by the
 * scheduler.
 */
class SkipWhileNodeChangesPaused
{
    public function handle(object $job, Closure $next): void
    {
        if (app(NodeChangePause::class)->isActive()) {
            return;
        }

        try {
            $next($job);
        } catch (NodeChangesPausedException) {
            // Paused after the job started.
        }
    }
}
