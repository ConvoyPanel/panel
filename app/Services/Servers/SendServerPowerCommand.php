<?php

namespace App\Services\Servers;

use App\Data\Server\Proxmox\ServerStateData;
use App\Enums\Server\FailureCause;
use App\Enums\Server\PowerCommand;
use App\Enums\Server\PowerState;
use App\Enums\Server\ServerFlagReason;
use App\Enums\Server\ServerLifecycle;
use App\Exceptions\Http\Node\NoQuorumException;
use App\Exceptions\Http\RefusedException;
use App\Exceptions\Http\Server\GuestIdentityException;
use App\Exceptions\Http\Server\GuestMissingException;
use App\Exceptions\Http\Server\NetworkPendingException;
use App\Exceptions\Http\Server\PowerActionInProgressException;
use App\Exceptions\Http\Server\PowerActionRefusedException;
use App\Exceptions\Http\Server\ServerSuspendedException;
use App\Exceptions\Http\Server\ServerUnavailableException;
use App\Exceptions\Proxmox\RequestException;
use App\Jobs\Server\FinishPowerActionJob;
use App\Jobs\Server\ReadGuestStateJob;
use App\Models\ProvisioningRun;
use App\Models\Server;
use App\Services\Nodes\NodeQuorumService;
use App\Services\Proxmox\ProxmoxTaskWatcher;
use App\Services\Proxmox\Server\ProxmoxPowerClient;
use App\Services\Proxmox\Server\ProxmoxServerClient;
use App\Services\Servers\Power\ServerPowerLockService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Sleep;
use Throwable;

/**
 * Shared power-action pipeline for interactive (non-deployment) power commands.
 *
 * Both the client and admin server controllers delegate here so there is one
 * PowerCommand vocabulary and one path to Proxmox. The only difference between
 * the two surfaces is authorization/scoping (owner-scoped vs. root-admin),
 * which lives in the request/route layer — not here.
 */
class SendServerPowerCommand
{
    public function __construct(
        private ProxmoxPowerClient $client,
        private ServerPowerLockService $lock,
        private ProxmoxTaskWatcher $tasks,
        private GuestIdentityService $identity,
        private NodeQuorumService $quorum,
        private ProxmoxServerClient $serverClient,
    ) {}

    /**
     * The commands Proxmox refuses without quorum. It shuts a guest down for a restart first, and
     * then doesn't start it, so that has to be known before anything is sent.
     */
    private const QUORUM_COMMANDS = [PowerCommand::START, PowerCommand::RESTART];

    /**
     * The commands Proxmox also runs while a backup has the guest locked. A guest paused then is
     * still paused after the backup. Proxmox also takes `start` for a guest that was off, and that
     * one is let through: the guest runs on when the backup ends.
     */
    private const COMMANDS_PAST_BACKUP_LOCK = [PowerCommand::SUSPEND, PowerCommand::RESUME];

    /** The commands that ask the guest's operating system, which can't answer while it's paused. */
    private const COMMANDS_FOR_GUEST = [PowerCommand::SHUTDOWN, PowerCommand::RESTART];

    /**
     * Seconds to watch the task for a refusal. Proxmox accepts a command for a locked guest and
     * then fails its task at once, so without this the panel reports it as sent and nothing
     * happens.
     */
    private const REFUSAL_WAIT_SECONDS = 1;

    /** How soon after its task a resumed guest has written to its disk, about. */
    private const RESUMED_AFTER_US = 500_000;

    /** How long a guest whose power was cut takes to be off, about. */
    private const STOP_SECONDS = 3;

    /** The commands that cut the power, and so don't have to wait for a guest to shut down. */
    private const FORCING_COMMANDS = [PowerCommand::KILL, PowerCommand::RESET];

    /**
     * A shutdown and a restart give the guest five minutes. Meanwhile `kill` takes over from
     * either and stops the guest at once, and `reset` does the same and starts it again. `reset`
     * is a stop and a start then, so that a server restarted to apply its new settings gets them.
     *
     * @throws GuestMissingException
     * @throws PowerActionInProgressException if another power action is in flight
     * @throws GuestIdentityException if the VM isn't the server's
     * @throws NetworkPendingException if the guest would start with the network of the node it left
     * @throws NoQuorumException if Proxmox couldn't start the guest
     * @throws PowerActionRefusedException if Proxmox's task fails right away, or a backup has the guest
     * @throws RefusedException if it's paused, so its operating system can't be asked to shut down, or paused again after `resume`
     * @throws ServerSuspendedException
     * @throws ServerUnavailableException while something else is done to the server
     * @throws RequestException
     * @throws ConnectionException
     */
    public function handle(Server $server, PowerCommand $command): void
    {
        $this->assertAllowed($server, $command);

        $isRestartKept = $this->lock->unfinishedRestart($server) !== null;
        $replaced = null;

        // Claim the per-server lock before touching Proxmox so two concurrent
        // requests can't enqueue conflicting tasks. Throws 409 if held.
        if (in_array($command, self::FORCING_COMMANDS, true) && $takeover = $this->lock->takeOver($server, $command)) {
            [$pending, $replaced] = $takeover;
        } else {
            $pending = $this->lock->acquire($server, $command);
        }

        $isStartedAfter = $command === PowerCommand::RESET && ($replaced !== null || $isRestartKept);

        try {
            $this->identity->assertNotReplaced($server);

            if (in_array($command, self::COMMANDS_PAST_BACKUP_LOCK, true)) {
                $this->assertNotLocked($server);
            }

            if (in_array($command, self::COMMANDS_FOR_GUEST, true)) {
                $this->assertNotPaused($server);
            }

            if ($isStartedAfter || in_array($command, self::QUORUM_COMMANDS, true)) {
                $this->quorum->assertPresent($server->node);
            }

            if ($replaced !== null) {
                $this->lock->endTask($server, $replaced);
            }

            $upid = $this->client->setServer($server)->send($isStartedAfter ? PowerCommand::KILL : $command);
        } catch (Throwable $e) {
            // The command never landed — free the lock so the user can retry
            // immediately rather than waiting out the TTL.
            $replaced !== null ? $this->lock->restore($server, $replaced) : $this->lock->release($server);

            throw $e instanceof RequestException && str_contains($e->getMessage(), 'VM is paused')
                ? $this->paused()
                : $e;
        }

        if ($isStartedAfter) {
            $this->lock->keepRestart($server, $pending);
        }

        $hasEnded = $this->watch($server, $upid, $isStartedAfter);

        if ($hasEnded && $command === PowerCommand::RESUME) {
            $this->assertResumed($server);
        }

        if ($isStartedAfter) {
            FinishPowerActionJob::dispatch($server->id, $pending->requestedAt)->delay(self::STOP_SECONDS);
        } elseif (in_array($command, self::COMMANDS_FOR_GUEST, true)) {
            FinishPowerActionJob::dispatch($server->id, $pending->requestedAt)
                ->delay(ProxmoxPowerClient::SHUTDOWN_TIMEOUT + self::STOP_SECONDS);
        }

        // A guest that restarts is off for a moment and then runs again, as it did before.
        if ($command !== PowerCommand::RESTART && ! $isStartedAfter) {
            ReadGuestStateJob::afterCommand($server, $upid);
        }

        $this->startProvisioningClock($server, $command);
    }

    /**
     * Start a guest that has stopped for a restart which Proxmox doesn't finish itself: one that
     * was forced, or one whose guest took longer than Proxmox waited.
     *
     * @throws GuestMissingException
     * @throws PowerActionInProgressException
     * @throws GuestIdentityException
     * @throws NoQuorumException
     * @throws PowerActionRefusedException
     * @throws ServerSuspendedException
     * @throws ServerUnavailableException
     * @throws RequestException
     * @throws ConnectionException
     */
    public function startAgain(Server $server): void
    {
        // The guest stopped long after it was asked to, so this is a start like any other.
        if ($this->lock->pending($server) === null) {
            $entry = $this->lock->unfinishedRestart($server)['entry'] ?? null;

            $this->handle($server, PowerCommand::START);
            $this->lock->markSucceeded($entry);

            return;
        }

        $this->assertAllowed($server, PowerCommand::START);
        $this->identity->assertNotReplaced($server);
        $this->quorum->assertPresent($server->node);

        // Not watched for a refusal here. The lock is still the restart's, and what comes of this
        // task is what comes of the restart.
        $this->lock->attachTask($server, $this->client->setServer($server)->send(PowerCommand::START), isStartedAfter: true);
        $this->lock->markStarting($server);
    }

    /**
     * @throws GuestMissingException
     * @throws NetworkPendingException
     * @throws RefusedException
     * @throws ServerSuspendedException
     * @throws ServerUnavailableException
     */
    private function assertAllowed(Server $server, PowerCommand $command): void
    {
        if ($server->isSuspended() && $command->startsGuest()) {
            throw new ServerSuspendedException;
        }

        if (! in_array($command, $this->allowedDuring($server->lifecycle), true)) {
            throw new ServerUnavailableException($server, isForSuspension: false);
        }

        if ($command->startsGuest() && UnfinishedMigrationService::mustStayOff($server)) {
            throw new NetworkPendingException;
        }

        if ($server->flag_reason === ServerFlagReason::RESTORE_INCOMPLETE && $command->startsGuest()) {
            throw RefusedException::conflict(
                'restore_incomplete',
                __("This server's network and firewall settings couldn't be applied after its last restore, so it can't be started. An administrator can apply them again."),
            );
        }

        // Before Proxmox, whose refusal is a file path on the node.
        if ($server->flag_reason === ServerFlagReason::GUEST_MISSING) {
            throw new GuestMissingException($server);
        }
    }

    /**
     * The commands that don't get in the way of what is done to the server.
     *
     * Proxmox doesn't refuse the others: a guest that is being created or restored is locked, and a
     * start waits for the lock and then boots a guest without its network. A move copies the
     * guest's disks, so starting or stopping it undoes the move.
     *
     * @return list<PowerCommand>
     */
    private function allowedDuring(ServerLifecycle $lifecycle): array
    {
        return match ($lifecycle) {
            ServerLifecycle::READY, ServerLifecycle::MIGRATION_FAILED => PowerCommand::cases(),
            // What it left can be running, but was never finished.
            ServerLifecycle::INSTALL_FAILED => [PowerCommand::SHUTDOWN, PowerCommand::KILL],
            // It waits up to five minutes for the guest to shut down.
            ServerLifecycle::RESTORING_BACKUP => [PowerCommand::KILL],
            ServerLifecycle::DEFERRED_OS_SELECTION,
            ServerLifecycle::INSTALLING,
            ServerLifecycle::MIGRATING,
            ServerLifecycle::DELETING,
            ServerLifecycle::DELETION_FAILED => [],
        };
    }

    /**
     * @throws PowerActionRefusedException
     * @throws RequestException
     * @throws ConnectionException
     */
    private function assertNotLocked(Server $server): void
    {
        // The backup's row is there before Proxmox has locked the guest.
        if ($server->backups()->running()->exists() || $this->serverClient->setServer($server)->getState()->isLocked) {
            throw new PowerActionRefusedException('VM is locked');
        }
    }

    /**
     * Before a shutdown or a restart. Proxmox doesn't refuse one for a guest that is paused because
     * its storage is full: the task runs into its timeout, and the guest still gets the request
     * when it's resumed, and goes off then.
     *
     * @throws RefusedException
     * @throws ConnectionException
     */
    public function assertNotPaused(Server $server): void
    {
        try {
            $state = $this->serverClient->setServer($server)->getState();
        } catch (RequestException) {
            // Such as a missing guest, which Proxmox's answer to the command says better.
            return;
        }

        if ($state->powerState === PowerState::PAUSED) {
            throw $this->paused();
        }
    }

    /**
     * Proxmox resumes a guest whose storage is still full, and pauses it again as soon as the guest
     * writes.
     *
     * @throws RefusedException
     */
    private function assertResumed(Server $server): void
    {
        Sleep::usleep(self::RESUMED_AFTER_US);

        // The guest was resumed, so a node that doesn't say how it is now doesn't make this fail.
        $state = rescue(fn (): ServerStateData => $this->serverClient->setServer($server)->getState(), report: false);

        if ($state?->powerState !== PowerState::PAUSED) {
            return;
        }

        $this->lock->release($server);

        throw RefusedException::conflict('server_paused', __('The server paused again right after it was resumed. Its storage is probably full.'))
            ->forCustomers(__("The server couldn't be resumed. Contact your provider."));
    }

    private function paused(): RefusedException
    {
        return RefusedException::conflict('server_paused', __('The server is paused. Resume it, or force it off.'));
    }

    /**
     * Record the task the command spawned so the lock clears when Proxmox reports it finished,
     * rather than only when the TTL fires.
     *
     * @return bool whether the task has ended already
     *
     * @throws GuestMissingException
     * @throws PowerActionRefusedException
     */
    private function watch(Server $server, ?string $upid, bool $isStartedAfter): bool
    {
        $this->lock->attachTask($server, $upid, $isStartedAfter);

        $task = $upid === null ? null : $this->tasks->await($server->node, $upid, self::REFUSAL_WAIT_SECONDS);
        $reason = $task === null ? null : $this->tasks->failureReason($task);

        if ($reason !== null) {
            $this->lock->release($server);
            $this->lock->forgetRestart($server);

            throw FailureCause::classify($reason) === FailureCause::GuestMissing
                ? new GuestMissingException($server)
                : new PowerActionRefusedException($reason);
        }

        return $task !== null;
    }

    private function startProvisioningClock(Server $server, PowerCommand $command): void
    {
        // A server built without being started has not run its provisioner
        // scripts yet, so their timeout starts here rather than at the build.
        if (in_array($command, [PowerCommand::START, PowerCommand::RESTART, PowerCommand::RESET], true)) {
            ProvisioningRun::startClockFor($server);
        }
    }
}
