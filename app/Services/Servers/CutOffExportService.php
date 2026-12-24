<?php

namespace App\Services\Servers;

use App\Data\Cluster\ServerResourceData;
use App\Data\Server\Proxmox\Activity\TaskData;
use App\Enums\Activity\TaskStatus;
use App\Enums\Server\DeploymentStatus;
use App\Enums\Server\PowerCommand;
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
     * Whether the guest is free of it. If not, this does the next thing about it and wants to be
     * asked again in a few seconds.
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    public function isCleared(ServerMigrationTransfer $transfer): bool
    {
        $node = $transfer->sourceNode;
        $status = $this->guests->getGuestStatus($node, $transfer->source_vmid);
        $isLocked = ($status['lock'] ?? null) === ProxmoxLock::BACKUP->value;

        $isHeldPaused = ($status['qmpstatus'] ?? null) === 'prelaunch';

        if (! $isLocked && ! $isHeldPaused) {
            $this->explain($transfer, null);

            return true;
        }

        if ($transfer->export_lost_at === null) {
            $transfer->forceFill(['export_lost_at' => now()])->save();
        }

        if ($transfer->export_lost_at->gt(now()->subSeconds(self::ANCHOR_SECONDS))) {
            return false;
        }

        if ($this->isInUse($transfer)) {
            $this->explain($transfer, $isLocked ? sprintf(
                $isHeldPaused && $transfer->was_running
                    ? 'Start the server to resume it, then run `qm unlock %d` on %s.'
                    : 'Run `qm unlock %d` on %s.',
                $transfer->source_vmid,
                $node->name,
            ) : null);

            return false;
        }

        // The unlocking isn't a call to the VM, so nothing else checks whose it is.
        $this->identity->assertNotReplaced($transfer->server);

        if ($isLocked) {
            $this->guests->clearBackupLocks($node, $transfer->source_vmid);

            return false;
        }

        $this->power->setServer($transfer->server)->send(PowerCommand::KILL);

        return false;
    }

    /**
     * Says at the step that failed the move that the guest is still locked, and what an
     * administrator can do. Null takes that away again.
     */
    private function explain(ServerMigrationTransfer $transfer, ?string $remedy): void
    {
        $step = $transfer->deployment->steps()->firstWhere('status', DeploymentStatus::FAILED);

        if ($step === null) {
            return;
        }

        $locked = sprintf('VM %d is still locked by the export.', $transfer->source_vmid);
        $reason = trim(Str::before((string) $step->error_message, $locked));

        if ($remedy !== null) {
            $added = "{$locked} {$remedy}";
            $reason = trim(Str::limit($reason, FailureReason::MAX_LENGTH - mb_strlen($added) - 2, '…')." {$added}");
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
            ->contains(fn (TaskData $task) => $activity->getStatus($task->uniqueProcessId)->status === TaskStatus::RUNNING);

        return $isBackingUp || $this->resources->setNode($node)->getResources()->contains(
            fn (ServerResourceData $guest) => $guest->nodeName === $node->name
                && $guest->vmid !== $transfer->source_vmid
                && $guest->lockStatus === ProxmoxLock::BACKUP,
        );
    }
}
