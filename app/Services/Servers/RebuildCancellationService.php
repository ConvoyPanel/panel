<?php

namespace App\Services\Servers;

use App\Enums\Server\DeploymentStatus;
use App\Enums\Server\DeploymentType;
use App\Exceptions\Http\RefusedException;
use App\Jobs\Middleware\StopWithRebuild;
use App\Models\Deployment;
use App\Models\DeploymentStep;
use App\Models\Server;
use App\Services\Proxmox\Server\ProxmoxActivityClient;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\DB;

/**
 * Canceling a rebuild while it downloads its image. Until the old guest is stopped nothing about
 * the server has changed, so it is simply what it was before.
 *
 * The rebuild ends here, not at its next job: a download can hang for most of an hour. Its chain
 * notices and ends itself ({@see StopWithRebuild}).
 */
class RebuildCancellationService
{
    public function __construct(private ProxmoxActivityClient $activity) {}

    /** @throws RefusedException */
    public function cancel(Server $server): Deployment
    {
        [$deployment, $download] = DB::transaction(function () use ($server) {
            // The same lock as the one the stop of the old guest starts under.
            $deployment = $server->deployments()->nonCompleted()
                ->where('type', DeploymentType::REINSTALL)
                ->latest('id')
                ->lockForUpdate()
                ->first();

            // One whose server is being deleted has nothing to go back to.
            if ($deployment === null || $server->refresh()->lifecycle->isBeingDeleted()) {
                throw RefusedException::conflict('no_running_rebuild', __("This server isn't being rebuilt."));
            }

            if (! $this->isCancelable($deployment)) {
                throw RefusedException::conflict('rebuild_past_cancel', __("The old system is already being erased, so this rebuild can't be canceled anymore."));
            }

            $step = $deployment->steps->firstWhere('name', 'fetch-image');

            $step?->markCanceled();
            $deployment->forceFill(['context->cancel_requested' => true])->save();
            $deployment->fail();

            return [$deployment, $step?->task_upid];
        });

        if (filled($download)) {
            try {
                $this->activity->setNode($server->node)->stop($download);
            } catch (RequestException|ConnectionException) {
                // The rebuild is over either way. A download that goes on leaves an image the
                // next one can use.
            }
        }

        return $deployment;
    }

    public function isCancelable(Deployment $deployment): bool
    {
        return $deployment->type === DeploymentType::REINSTALL
            && ! $deployment->status->isTerminal()
            && $deployment->steps->every(fn (DeploymentStep $step): bool => $step->name === 'fetch-image'
                || $step->status === DeploymentStatus::PENDING);
    }

    /**
     * Whether a rebuild goes on with `$step`. Once it has gone on with anything after the
     * download, it can't be canceled anymore.
     */
    public function goesOnWith(DeploymentStep $step): bool
    {
        return DB::transaction(function () use ($step) {
            $deployment = Deployment::query()->lockForUpdate()->findOrFail($step->deployment_id);

            if ($deployment->isCancelRequested()) {
                return false;
            }

            if ($step->name !== 'fetch-image') {
                $step->markRunning();
            }

            return true;
        });
    }
}
