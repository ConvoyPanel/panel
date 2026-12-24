<?php

namespace App\Jobs\Server;

use App\Enums\Activity\TaskExitStatus;
use App\Enums\Activity\TaskStatus;
use App\Enums\Server\DeploymentType;
use App\Enums\Server\PowerCommand;
use App\Enums\Server\PowerState;
use App\Enums\Server\VmidOwner;
use App\Exceptions\Http\Server\GuestIdentityException;
use App\Exceptions\Proxmox\RequestException;
use App\Jobs\Middleware\GiveUpOnFailure;
use App\Jobs\Middleware\StopWithMigration;
use App\Jobs\Middleware\StopWithRebuild;
use App\Models\DeploymentStep;
use App\Services\Nodes\NodeQuorumService;
use App\Services\Proxmox\Server\ProxmoxActivityClient;
use App\Services\Proxmox\Server\ProxmoxPowerClient;
use App\Services\Proxmox\Server\ProxmoxServerClient;
use App\Services\Servers\GuestIdentityService;
use App\Services\Servers\Power\ServerPowerLockService;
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
use RuntimeException;

use function now;

/**
 * Owns the `stop-vm` step: it sends one stop exactly once and then polls the
 * guest until it reports STOPPED. A VM that is already gone counts as stopped,
 * so a nonexistent-VM error at either point completes the step. So does another
 * guest at the server's VMID, which is left alone. A migration checks whose guest
 * it is before it starts.
 *
 * The stop is a KILL unless the job is graceful. A delete or rebuild destroys
 * the guest next, so there is nothing on its disks to save. A migration copies
 * those disks, and a kill loses whatever the guest hadn't written yet, so it
 * shuts the guest down and kills it only if it hasn't stopped in time.
 */
class StopVmJob implements ShouldQueue
{
    use Dispatchable, FailsWithStep, HandlesProxmoxErrors, InteractsWithQueue, Queueable, SerializesModels;

    /** How long a graceful stop gives the guest to shut down before Proxmox kills it. */
    public const SHUTDOWN_TIMEOUT = 120;

    /**
     * Not promoted, so a payload queued before this existed reads the default
     * rather than an uninitialized property (see QueuedJobSignatures).
     */
    public bool $graceful = false;

    public function retryUntil(): Carbon
    {
        // Longer than the ten minutes a node that doesn't answer gets, after the shutdown's own
        // wait.
        return now()->addSeconds(($this->graceful ? self::SHUTDOWN_TIMEOUT : 0) + 900);
    }

    public function middleware(): array
    {
        return [new SkipIfBatchCancelled, new StopWithMigration, new StopWithRebuild, new GiveUpOnFailure(minutes: 10)];
    }

    public function __construct(
        #[WithoutRelations]
        public DeploymentStep $step,
        bool $graceful = false,
    ) {
        $this->graceful = $graceful;
    }

    /**
     * @throws RequestException
     * @throws ConnectionException
     */
    public function handle(
        ProxmoxPowerClient $power,
        ProxmoxServerClient $client,
        ProxmoxActivityClient $activity,
        GuestIdentityService $identity,
        NodeQuorumService $quorum,
        ServerPowerLockService $powerLock,
    ): void {
        $server = $this->step->deployment->server;

        try {
            $this->step->kickOnce(function () use ($power, $identity, $quorum, $powerLock, $server) {
                if ($this->graceful) {
                    $powerLock->endWait($server);

                    return $power->setServer($server)->shutDownOrKill(self::SHUTDOWN_TIMEOUT);
                }

                $identity->assertOwn($server);

                // The image can take a while to download, so what was checked when the rebuild
                // started may not hold anymore. After this step there is no way back.
                if ($this->step->deployment->type === DeploymentType::REINSTALL) {
                    $quorum->assertPresent($server->node);
                }

                // A shutdown its owner asked for would hold the guest's lock for minutes.
                $powerLock->endWait($server);

                return $power->setServer($server)->send(PowerCommand::KILL);
            });

            $state = $client->setServer($server)->getState();
        } catch (GuestIdentityException $e) {
            // Not knowing whose it is ends the step. A guest that is clearly not the server's
            // doesn't stand in the way of deleting or rebuilding it.
            if ($e->owner === VmidOwner::UNKNOWN) {
                throw $e;
            }

            $this->step->markCompleted();

            return;
        } catch (RequestException $e) {
            if (! $this->isNonexistentVMError($e)) {
                throw $e;
            }

            $this->logSwallowedNonexistentVM($server, 'stop');

            // Already gone is already stopped.
            $this->step->markCompleted();

            return;
        }

        // One that is held paused still has its disks open.
        if ($state->powerState === PowerState::STOPPED && ! $state->isHeldPaused) {
            $this->step->markCompleted();

            return;
        }

        // A stop Proxmox refused, for a locked guest say, never brings the
        // guest down, and waiting out the poll would only hide why.
        $upid = $this->step->task_upid;
        $task = $upid !== null ? $activity->setServer($server)->getStatus($upid) : null;

        if ($task?->status === TaskStatus::STOPPED && ! $task->exitStatus instanceof TaskExitStatus) {
            $this->fail(new RuntimeException(sprintf(
                'Proxmox could not stop this guest: %s',
                $task->exitStatus ?? 'the task failed without a reason.',
            )));

            return;
        }

        $this->release(1);
    }
}
