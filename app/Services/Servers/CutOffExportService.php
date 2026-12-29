<?php

namespace App\Services\Servers;

use App\Data\Cluster\ServerResourceData;
use App\Data\Server\Proxmox\Activity\TaskData;
use App\Enums\Activity\TaskStatus;
use App\Enums\Server\CutOffExport;
use App\Enums\Server\DeploymentStatus;
use App\Enums\Server\PowerCommand;
use App\Enums\Server\PowerState;
use App\Enums\Server\ProxmoxLock;
use App\Exceptions\Proxmox\RequestException;
use App\Models\ServerMigrationTransfer;
use App\Services\Proxmox\Cluster\ProxmoxResourceClient;
use App\Services\Proxmox\Server\ProxmoxActivityClient;
use App\Services\Proxmox\Server\ProxmoxMigrationClient;
use App\Services\Proxmox\Server\ProxmoxPowerClient;
use App\Support\FailureReason;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Str;

/**
 * Puts the source guest right after an export that was cut off.
 *
 * `vzdump` locks the guest and starts it paused. When it's killed along with Anchor, both stay:
 * Proxmox says that the guest runs, and refuses to stop, export or migrate it. An Anchor that
 * knows about this clears it when it starts again. The panel does it for the older ones.
 */
class CutOffExportService
{
    /** How long Anchor gets to clear it before the panel does. */
    private const ANCHOR_SECONDS = 60;

    public function __construct(
        private ProxmoxMigrationClient $guests,
        private ProxmoxPowerClient $power,
        private ProxmoxActivityClient $activity,
        private ProxmoxResourceClient $resources,
        private GuestIdentityService $identity,
    ) {}

    /** Whether the export may have been cut off: it was asked for, and nothing came of it. */
    public static function mayHaveLeftSomething(ServerMigrationTransfer $transfer): bool
    {
        return $transfer->export_job_id !== null && $transfer->artifact === null;
    }

    /**
     * Does the next thing about it, and says how the guest is. Until it's cleared, this wants to
     * be asked again.
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    public function clear(ServerMigrationTransfer $transfer): CutOffExport
    {
        $node = $transfer->sourceNode;
        $status = $this->guests->getGuestStatus($node, $transfer->source_vmid);
        $isLocked = ($status['lock'] ?? null) === ProxmoxLock::BACKUP->value;

        $isHeldPaused = ($status['qmpstatus'] ?? null) === 'prelaunch';

        if (! $isLocked && ! $isHeldPaused) {
            $this->explain($transfer, isLocked: false);

            return CutOffExport::CLEARED;
        }

        if ($transfer->export_lost_at === null) {
            $transfer->forceFill(['export_lost_at' => now()])->save();
        }

        if ($transfer->export_lost_at->gt(now()->subSeconds(self::ANCHOR_SECONDS))) {
            return CutOffExport::WAITING;
        }

        if ($this->isInUse($transfer)) {
            $this->explain($transfer, $isLocked);

            return match (true) {
                $isLocked && $isHeldPaused => CutOffExport::PAUSED,
                $isLocked && ($status['status'] ?? null) === PowerState::RUNNING->value => CutOffExport::RUNNING,
                default => CutOffExport::WAITING,
            };
        }

        // The unlocking isn't a call to the VM, so nothing else checks whose it is.
        $this->identity->assertNotReplaced($transfer->server);

        if ($isLocked) {
            $this->guests->clearBackupLocks($node, $transfer->source_vmid);

            return CutOffExport::WAITING;
        }

        $this->power->setServer($transfer->server)->send(PowerCommand::KILL);

        return CutOffExport::WAITING;
    }

    /**
     * Says at the step that failed the move that the guest is still locked, and what an
     * administrator can do, or takes that away again.
     */
    private function explain(ServerMigrationTransfer $transfer, bool $isLocked): void
    {
        $step = $transfer->deployment->steps()->firstWhere('status', DeploymentStatus::FAILED);

        if ($step === null) {
            return;
        }

        $notice = sprintf(
            "VM %1\$d is still locked by the export, so it can't be shut down, backed up or moved. `qm unlock %1\$d` on %2\$s removes the lock.",
            $transfer->source_vmid,
            $transfer->sourceNode->name,
        );
        $reason = trim(Str::before((string) $step->error_message, $notice));

        if ($isLocked) {
            $reason = trim(Str::limit($reason, FailureReason::MAX_LENGTH - mb_strlen($notice) - 2, '…')." {$notice}");
        }

        $step->update(['error_message' => $reason === '' ? null : $reason]);
    }

    /**
     * Whether the lock may belong to somebody else: a backup runs on the node, or another guest
     * there has such a lock, which clearing this one would take away.
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    private function isInUse(ServerMigrationTransfer $transfer): bool
    {
        $node = $transfer->sourceNode;
        $activity = $this->activity->setNode($node);

        // The list still has a task that was killed, so each one is asked for its state.
        $isBackingUp = $activity->getActiveNodeTasks('vzdump')
            ->contains(fn (TaskData $task): bool => $activity->getStatus($task->uniqueProcessId)->status === TaskStatus::RUNNING);

        return $isBackingUp || $this->resources->setNode($node)->getResources()->contains(
            fn (ServerResourceData $guest): bool => $guest->nodeName === $node->name
                && $guest->vmid !== $transfer->source_vmid
                && $guest->lockStatus === ProxmoxLock::BACKUP,
        );
    }
}
