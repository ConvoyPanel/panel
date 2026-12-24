<?php

namespace App\Jobs\Middleware;

use App\Enums\Server\DeploymentType;
use App\Enums\Server\ServerLifecycle;
use App\Models\Deployment;
use App\Models\Server;
use Closure;

/**
 * On the jobs that install a server: ends their chain once the server is being deleted. They would
 * go on configuring and starting a VM that the deletion is about to stop.
 */
class StopWithDeletion
{
    /** @param  object  $job  a job with a `$step` or a `$deployment` */
    public function handle(object $job, Closure $next): void
    {
        $step = $job->step ?? null;
        /** @var Deployment $deployment */
        $deployment = $step->deployment ?? $job->deployment;

        // A deletion stops and deletes the VM with some of the same jobs.
        if ($deployment->type === DeploymentType::DELETE || ! $this->isDeleting($deployment)) {
            $next($job);

            return;
        }

        // Not a failure: nobody is to hear that the install of a deleted server failed.
        $step?->markCanceled();
        $deployment->abandon();
        $job->chained = [];
    }

    private function isDeleting(Deployment $deployment): bool
    {
        // Read again: the job's own copy can be from before the deletion.
        $lifecycle = Server::query()->whereKey($deployment->server_id)->value('lifecycle');

        return ! $lifecycle instanceof ServerLifecycle || $lifecycle->isBeingDeleted();
    }
}
