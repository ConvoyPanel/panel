<?php

namespace App\Jobs\Server;

use App\Enums\Server\PowerState;
use App\Enums\Server\VmidOwner;
use App\Exceptions\Proxmox\RequestException;
use App\Jobs\Middleware\StopWithMigration;
use App\Models\DeploymentStep;
use App\Models\Server;
use App\Models\ServerMigrationTransfer;
use App\Services\Proxmox\ProxmoxTaskWatcher;
use App\Services\Proxmox\Server\ProxmoxServerClient;
use App\Services\Servers\GuestIdentityService;
use App\Services\Servers\ServerBuildService;
use App\Support\Jobs\TransientFailure;
use App\Traits\HandlesProxmoxErrors;
use App\Traits\Jobs\FailsWithStep;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Queue\Attributes\WithoutRelations;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\SkipIfBatchCancelled;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

use function now;

/**
 * Owns the `destroy-source` step: removes the guest from the node it came
 * from, once the copy on the destination has been verified.
 *
 * This is the point of no return, and it is guarded twice. The chain will not
 * reach it before {@see VerifyMigratedGuestJob}, and this job refuses to run
 * against a transfer that verification did not stamp. A guard that duplicates
 * the chain's own ordering is worth having when the thing it prevents is
 * destroying the only remaining copy of somebody's server.
 *
 * Once the delete has been asked for, this job doesn't fail. A delete the
 * source accepted, or one that timed out on the way there, may have removed
 * the source copy without the panel hearing back, and failing here used to
 * roll the migration back by deleting the verified copy as well: losing the
 * source node for half an hour at that moment left the guest on neither node.
 * So when the source doesn't confirm the delete within
 * {@see self::CONFIRM_MINUTES}, the step is marked failed with the reason, the
 * server is flagged for an admin, and the chain carries on and moves the
 * server to the destination.
 *
 * It works through the `servers` row as it stands, which still names the
 * source node and the source VMID: the rebind is the next step, deliberately,
 * so a failure here leaves a row that describes where the guest actually is.
 */
class DestroySourceGuestJob implements ShouldQueue
{
    use Dispatchable, FailsWithStep, HandlesProxmoxErrors, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * How long the source has to confirm the delete, counted from the first
     * time it was asked, before the migration finishes without it. The guest
     * is down until then.
     */
    public const CONFIRM_MINUTES = 10;

    /** The same, once Proxmox has answered with a refusal that won't pass on its own. */
    public const REFUSED_MINUTES = 1;

    /**
     * Well past the confirmation window, so this job decides when to stop
     * waiting rather than the queue failing it.
     */
    public function retryUntil(): Carbon
    {
        return now()->addHours(2);
    }

    public function middleware(): array
    {
        return [new SkipIfBatchCancelled, new StopWithMigration];
    }

    public function __construct(
        #[WithoutRelations]
        public DeploymentStep $step,
        public int $transferId,
    ) {}

    public function handle(
        ServerBuildService $service,
        ProxmoxServerClient $client,
        ProxmoxTaskWatcher $tasks,
        GuestIdentityService $identity,
    ): void {
        $transfer = ServerMigrationTransfer::findOrFail($this->transferId);

        if (! $transfer->isVerified()) {
            throw new RuntimeException(
                'The destination guest has not been verified, so the source guest will not be destroyed.',
            );
        }

        if ($transfer->isCommitted()) {
            $this->step->markCompleted();

            return;
        }

        $server = $this->step->deployment->server;

        if ($transfer->source_destroy_requested_at === null) {
            // Started by hand, or by HA, since the copy was made: it has
            // writes the copy doesn't, so the copy is the one to give up.
            if ($this->isRunning($client, $server) === true
                && $identity->identify($server) === VmidOwner::THIS_SERVER) {
                $this->fail(new RuntimeException(sprintf(
                    'The VM was started on %s while it was being moved, so its copy is out of date.',
                    $transfer->sourceNode->name,
                )));

                return;
            }

            // Written before the request, never after it: a request that times
            // out may still have arrived, and from this moment on the rollback
            // leaves the destination alone.
            $transfer->forceFill(['source_destroy_requested_at' => now()])->save();
        }

        $failure = null;

        try {
            if ($this->remove($service, $tasks, $identity, $server)) {
                $this->commit($transfer);

                return;
            }
        } catch (Throwable $e) {
            // The agent gone, the connection dropped, anything else: all of
            // it is waited out the same way, because failing here is what
            // rolled the migration back.
            $failure = $e;
        }

        $patience = $failure !== null && $this->isFinal($failure) ? self::REFUSED_MINUTES : self::CONFIRM_MINUTES;

        if ($transfer->source_destroy_requested_at->lte(now()->subMinutes($patience))) {
            $this->finishWithoutConfirmation($transfer, $server, $failure, $this->isRunning($client, $server) === true);

            return;
        }

        $this->release($failure === null ? 3 : 15);
    }

    /**
     * Whether the source guest is gone. False while its delete runs, and an
     * exception when something is in the way.
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    private function remove(
        ServerBuildService $service,
        ProxmoxTaskWatcher $tasks,
        GuestIdentityService $identity,
        Server $server,
    ): bool {
        if ($this->step->task_upid === null) {
            $owner = $identity->identify($server);

            // Deleted by hand, and its number may be someone else's by now.
            if ($owner === VmidOwner::NO_GUEST || $owner === VmidOwner::ANOTHER_GUEST) {
                return true;
            }

            if ($owner === VmidOwner::UNKNOWN) {
                throw new RuntimeException("Convoy can't tell whether the VM there is this server's");
            }
        }

        try {
            // Leftover disks are kept here. Nodes outside one cluster can be
            // handed the same VMID, so on a storage both nodes use, a disk
            // named for the source's VMID may be the copy just restored.
            //
            // A delete that threw is sent again on the next attempt: kickOnce
            // only remembers one that was accepted.
            $this->step->kickOnce(fn () => $service->delete($server));

            if ($service->isVmDeleted($server)) {
                return true;
            }
        } catch (RequestException $e) {
            if (! $this->isNonexistentVMError($e)) {
                throw $e;
            }

            $this->logSwallowedNonexistentVM($server, 'destroy-source');

            return true;
        }

        $upid = $this->step->task_upid;
        $task = $upid === null ? null : $tasks->finished($server->node, $upid);
        $reason = $task === null ? null : $tasks->failureReason($task);

        if ($reason !== null) {
            // A node that restarted has lost the task ("unexpected status"),
            // and a busy disk or an offline storage fails it. Forgotten, so
            // the next attempt sends another.
            $this->step->update(['task_upid' => null]);

            throw new RuntimeException($reason);
        }

        return false;
    }

    /** Null when the node can't say. */
    private function isRunning(ProxmoxServerClient $client, Server $server): ?bool
    {
        try {
            return $client->setServer($server)->getState()->powerState !== PowerState::STOPPED;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Whether Proxmox said no, rather than not yet. The guest is down while
     * this waits, and its copy is ready. A source that is running isn't final:
     * going on would leave two servers with one address.
     */
    private function isFinal(Throwable $failure): bool
    {
        return ! TransientFailure::is($failure)
            && preg_match('/is running|unexpected status|interrupted by signal/i', $failure->getMessage()) !== 1;
    }

    /**
     * Record that the source guest is gone. Written here rather than by
     * whatever comes next, because the fact it records is this job's own and
     * a later step failing must not make it look untrue.
     */
    private function commit(ServerMigrationTransfer $transfer): void
    {
        $transfer->forceFill(['source_destroyed_at' => now()])->save();

        $this->step->markCompleted();
    }

    /**
     * Let the chain move the server to the destination without knowing
     * whether the source copy is gone. The step says why it didn't finish,
     * and the flag keeps it in front of an admin until the source node
     * answers without that VMID.
     */
    private function finishWithoutConfirmation(ServerMigrationTransfer $transfer, Server $server, ?Throwable $failure, bool $isRunning): void
    {
        $node = $transfer->sourceNode->name;

        Log::warning('Could not confirm the source guest was deleted; finishing the migration on the destination.', [
            'transfer' => $transfer->id,
            'server' => $server->id,
            'node' => $node,
            'vmid' => $transfer->source_vmid,
            'error' => $failure?->getMessage(),
        ]);

        $this->step->markFailed(new RuntimeException($failure !== null && $this->isFinal($failure)
            ? sprintf("%s didn't delete VMID %d: %s. Delete it there.", $node, $transfer->source_vmid, rtrim($failure->getMessage(), ". \n"))
            : sprintf("Couldn't confirm that %s deleted VMID %d. If it's still on %s, delete it there.", $node, $transfer->source_vmid, $node)));

        $transfer->flagSourceForReview($isRunning);
    }
}
