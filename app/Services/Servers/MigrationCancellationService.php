<?php

namespace App\Services\Servers;

use App\Enums\Server\DeploymentStatus;
use App\Enums\Server\DeploymentType;
use App\Exceptions\Http\RefusedException;
use App\Exceptions\Proxmox\RequestException;
use App\Jobs\Middleware\StopWithMigration;
use App\Jobs\Server\UndoLostMigrationJob;
use App\Models\Deployment;
use App\Models\DeploymentStep;
use App\Models\Server;
use App\Models\ServerMigrationTransfer;
use App\Services\Proxmox\Server\ProxmoxActivityClient;
use App\Support\Jobs\DeploymentPulse;
use Illuminate\Http\Client\ConnectionException;

/**
 * Canceling a running migration, which is possible until the old VM is deleted.
 *
 * It only asks. The chain's next job fails for it ({@see StopWithMigration}),
 * so the move is undone the way a failed one is, and never by two processes at
 * once.
 */
class MigrationCancellationService
{
    public function __construct(private ProxmoxActivityClient $activity) {}

    /**
     * @throws RequestException
     * @throws ConnectionException
     */
    public function cancel(Server $server): Deployment
    {
        $deployment = $server->deployments()->nonCompleted()->where('type', DeploymentType::MIGRATE)->latest('id')->first();

        if ($deployment === null) {
            throw RefusedException::conflict('no_running_migration', __("This server isn't being migrated."));
        }

        if (! $this->isCancelable($deployment)) {
            throw RefusedException::conflict('migration_past_cancel', __("The old VM is already being deleted, so this migration can't be canceled anymore."));
        }

        // Proxmox's own task ends the move when it is stopped, and MigrateVmJob sees that.
        $task = $this->proxmoxTask($deployment);

        if ($task !== null) {
            $this->activity->setServer($server)->stop($task);
        }

        $deployment->forceFill(['context->cancel_requested' => true])->save();

        if (! DeploymentPulse::isBeating($deployment->id)) {
            UndoLostMigrationJob::dispatch($deployment->id);
        }

        return $deployment;
    }

    public function isCancelable(Deployment $deployment): bool
    {
        if ($deployment->type !== DeploymentType::MIGRATE || $deployment->status->isTerminal()) {
            return false;
        }

        $transfer = ServerMigrationTransfer::firstWhere('deployment_id', $deployment->id);

        // `qm migrate` deletes the old VM itself, when it's done.
        return $transfer !== null
            ? ! $transfer->isPastPointOfNoReturn()
            : $deployment->steps->firstWhere('name', 'migrate-vm')?->status !== DeploymentStatus::COMPLETED;
    }

    /**
     * Whether the chain can end before this run of `$step`. Not while a task
     * in Proxmox is at the guest: a shutdown that is given up on still
     * happens, after the restart that was to undo it.
     */
    public function canStopBefore(DeploymentStep $step): bool
    {
        $hasTask = $step->task_upid !== null && in_array($step->name, ['stop-vm', 'migrate-vm'], true);

        return ! $hasTask && $this->isCancelable($step->deployment);
    }

    private function proxmoxTask(Deployment $deployment): ?string
    {
        $step = $deployment->steps->firstWhere('name', 'migrate-vm');

        return $step?->status === DeploymentStatus::RUNNING ? $step->task_upid : null;
    }
}
