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

        // Without a disposition, an older version of the panel started it and
        // didn't write down what finishing it takes.
        if ($transfer?->disposition !== null
            && $transfer->isPastPointOfNoReturn()
            && ! $deployment->status->isTerminal()) {
            if (! DeploymentPulse::isBeating($deployment->id)) {
                FinishMigrationJob::dispatch($transfer->id);
            }

            return;
        }

        if ($transfer?->isPastPointOfNoReturn() === false) {
            $this->rollback->rollback($transfer);
        } elseif ($transfer !== null && ! $transfer->isCommitted()) {
            $transfer->flagSourceForReview();
        } elseif ($transfer === null && $deployment !== null) {
            $this->restartStoppedGuest($server, $deployment);
        }

        if ($deployment !== null) {
            DeploymentStep::query()
                ->where('deployment_id', $deployment->id)
                ->where('status', DeploymentStatus::RUNNING)
                ->update([
                    'status' => DeploymentStatus::FAILED,
                    'completed_at' => now(),
                    'error_code' => FailureCause::Timeout->value,
                    'error_message' => 'Deployment timed out.',
                ]);
            $deployment->update(['status' => DeploymentStatus::FAILED, 'completed_at' => now()]);
        }

        $server->update([
            'lifecycle' => $deployment?->isCancelRequested() ? ServerLifecycle::READY : ServerLifecycle::MIGRATION_FAILED,
        ]);

        Address::releaseMigrationReservation(Address::query()->leakedByMigration()->pluck('id')->all());
    }

    /** `qm migrate` with new addresses starts by stopping the guest. */
    private function restartStoppedGuest(Server $server, Deployment $deployment): void
    {
        $wasStopped = $deployment->steps->firstWhere('name', 'stop-vm') !== null
            && $deployment->steps->firstWhere('name', 'migrate-vm')?->status !== DeploymentStatus::COMPLETED;

        if (! $wasStopped) {
            return;
        }

        try {
            $hasMoved = $this->migrateTask($deployment) instanceof TaskExitStatus;
        } catch (ConnectionException) {
            // The restart is retried for a day, and leaves a guest that isn't there alone.
            $hasMoved = false;
        }

        if (! $hasMoved) {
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
