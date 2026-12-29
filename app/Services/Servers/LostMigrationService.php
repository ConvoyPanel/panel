<?php

namespace App\Services\Servers;

use App\Enums\Activity\TaskExitStatus;
use App\Enums\Activity\TaskStatus;
use App\Enums\Server\DeploymentStatus;
use App\Enums\Server\FailureCause;
use App\Enums\Server\ServerLifecycle;
use App\Exceptions\Proxmox\RequestException;
use App\Jobs\Server\FinishMigrationJob;
use App\Jobs\Server\RestartSourceGuestJob;
use App\Models\Address;
use App\Models\Deployment;
use App\Models\DeploymentStep;
use App\Models\Server;
use App\Models\ServerMigrationTransfer;
use App\Services\Proxmox\Server\ProxmoxActivityClient;
use App\Support\Jobs\DeploymentPulse;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;

/**
 * Ends a migration whose jobs are gone, such as after Redis lost its queue.
 * Its chain can't do it, and a server that is migrating can't be started,
 * deleted or moved.
 */
class LostMigrationService
{
    public function __construct(
        private AnchorMigrationRollbackService $rollback,
        private ProxmoxActivityClient $activity,
        private MigrationOnbootService $onboot,
    ) {}

    /**
     * Whether Proxmox is still moving the guest on its own, without anybody
     * following it. Undoing waits for that.
     *
     * @throws ConnectionException when the node can't say
     */
    public function isStillMoving(Deployment $deployment): bool
    {
        return $this->migrateTask($deployment) === TaskStatus::RUNNING;
    }

    /** A migration that can't be undone anymore is finished on its destination. */
    public function undo(Server $server, ?Deployment $deployment): void
    {
        $transfer = ServerMigrationTransfer::firstWhere('deployment_id', $deployment?->id);
        $hasMoved = $transfer === null && $deployment !== null && $this->hasMovedInCluster($deployment);

        if ($deployment?->status->isTerminal() === false && UnfinishedMigrationService::isPastPointOfNoReturn($deployment)) {
            if (! DeploymentPulse::isBeating($deployment->id)) {
                FinishMigrationJob::dispatch($deployment->id);
            }

            return;
        }

        if ($transfer?->isPastPointOfNoReturn() === false) {
            $this->rollback->rollback($transfer);
        } elseif ($transfer !== null && ! $transfer->isCommitted()) {
            $transfer->flagSourceForReview();
        } elseif ($transfer === null && $deployment !== null && ! $hasMoved) {
            $this->restartGuest($server, $deployment);
        }

        // The server first: what listens for the deployment, such as a webhook, reports it too.
        DB::transaction(function () use ($server, $deployment): void {
            $server->update([
                'lifecycle' => $deployment?->isCancelRequested() ? ServerLifecycle::READY : ServerLifecycle::MIGRATION_FAILED,
            ]);

            DeploymentStep::query()
                ->where('deployment_id', $deployment?->id)
                ->where('status', DeploymentStatus::RUNNING)
                ->update([
                    'status' => DeploymentStatus::FAILED,
                    'completed_at' => now(),
                    'error_code' => FailureCause::Timeout->value,
                    'error_message' => 'Deployment timed out.',
                ]);
            $deployment?->update(['status' => DeploymentStatus::FAILED, 'completed_at' => now()]);
        });

        Address::releaseMigrationReservation(Address::query()->leakedByMigration()->pluck('id')->all());
    }

    /**
     * Whether `qm migrate` has moved the guest. Its step says so too from then
     * on, because the job that was to read that is gone.
     */
    private function hasMovedInCluster(Deployment $deployment): bool
    {
        $step = $deployment->steps->firstWhere('name', 'migrate-vm');

        try {
            $hasMoved = $this->migrateTask($deployment) instanceof TaskExitStatus;
        } catch (ConnectionException) {
            $hasMoved = false;
        }

        if ($hasMoved) {
            $step?->markCompleted();
        }

        return $hasMoved || $step?->status === DeploymentStatus::COMPLETED;
    }

    /**
     * `qm migrate` with new addresses starts by stopping the guest, and keeps
     * it from starting with its node. This is retried for a day, and leaves a
     * guest that isn't there alone.
     */
    private function restartGuest(Server $server, Deployment $deployment): void
    {
        if ($deployment->steps->firstWhere('name', 'stop-vm') !== null || $this->onboot->isHeld($deployment)) {
            RestartSourceGuestJob::dispatch($deployment->id, $server->node_id);
        }
    }

    /**
     * RUNNING, how the task ended if that was well, or null: there is no task,
     * it failed, or the node doesn't have its log anymore.
     *
     * @throws ConnectionException
     */
    private function migrateTask(Deployment $deployment): TaskStatus|TaskExitStatus|null
    {
        $upid = $deployment->steps->firstWhere('name', 'migrate-vm')?->task_upid;

        if ($upid === null) {
            return null;
        }

        try {
            $task = $this->activity->setServer($deployment->server)->getStatus($upid);
        } catch (RequestException) {
            return null;
        }

        return match (true) {
            $task->status === TaskStatus::RUNNING => TaskStatus::RUNNING,
            $task->exitStatus instanceof TaskExitStatus => $task->exitStatus,
            default => null,
        };
    }
}
