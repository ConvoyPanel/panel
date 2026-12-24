<?php

namespace App\Jobs\Middleware;

use App\Enums\Server\DeploymentType;
use App\Models\DeploymentStep;
use App\Services\Servers\RebuildCancellationService;
use Closure;

/**
 * On the jobs of a rebuild up to the one that stops the old guest: ends the chain of a rebuild
 * that was canceled, and closes the time in which it can be.
 */
class StopWithRebuild
{
    /** @param  object  $job  a job with a `$step` */
    public function handle(object $job, Closure $next): void
    {
        /** @var DeploymentStep $step */
        $step = $job->step;

        if ($step->deployment->type === DeploymentType::REINSTALL
            && ! app(RebuildCancellationService::class)->goesOnWith($step)) {
            // Not a failure: the server is already back, and may be rebuilding again.
            $job->chained = [];

            return;
        }

        $next($job);
    }
}
