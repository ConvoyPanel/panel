<?php

namespace App\Jobs\Middleware;

use App\Enums\Server\DeploymentType;
use App\Exceptions\Service\Server\MigrationCanceledException;
use App\Jobs\Server\UndoLostMigrationJob;
use App\Models\DeploymentStep;
use App\Services\Servers\MigrationCancellationService;
use App\Support\Jobs\DeploymentPulse;
use Closure;
use Illuminate\Queue\InteractsWithQueue;

/**
 * On every job of a migration: records that its chain is alive, ends it when
 * an admin cancels the move, and keeps a job that turns up late from going on
 * with a move that is already undone ({@see UndoLostMigrationJob}).
 */
class StopWithMigration
{
    /** @param  object  $job  a job using {@see InteractsWithQueue}, with a `$step` */
    public function handle(object $job, Closure $next): void
    {
        /** @var DeploymentStep $step */
        $step = $job->step;
        $deployment = $step->deployment;

        if ($deployment->type !== DeploymentType::MIGRATE) {
            $next($job);

            return;
        }

        if ($deployment->status->isTerminal()) {
            // Not a failure: that would undo the move a second time.
            $job->chained = [];

            return;
        }

        DeploymentPulse::beat($deployment->id);

        if ($deployment->isCancelRequested() && app(MigrationCancellationService::class)->canStopBefore($step)) {
            $job->fail(new MigrationCanceledException('The migration was canceled.'));

            return;
        }

        $next($job);
    }
}
