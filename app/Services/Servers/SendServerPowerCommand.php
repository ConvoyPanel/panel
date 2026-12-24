<?php

namespace App\Services\Servers;

use App\Enums\Server\PowerCommand;
use App\Enums\Server\ServerFlagReason;
use App\Enums\Server\ServerLifecycle;
use App\Exceptions\Http\Node\NoQuorumException;
use App\Exceptions\Http\RefusedException;
use App\Exceptions\Http\Server\GuestIdentityException;
use App\Exceptions\Http\Server\GuestMissingException;
use App\Exceptions\Http\Server\PowerActionInProgressException;
use App\Exceptions\Http\Server\PowerActionRefusedException;
use App\Exceptions\Http\Server\ServerSuspendedException;
use App\Exceptions\Proxmox\RequestException;
use App\Models\ProvisioningRun;
use App\Models\Server;
use App\Services\Nodes\NodeQuorumService;
use App\Services\Proxmox\ProxmoxTaskWatcher;
use App\Services\Proxmox\Server\ProxmoxPowerClient;
use App\Services\Servers\Power\ServerPowerLockService;
use Illuminate\Http\Client\ConnectionException;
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
    ) {}

    /** The commands that bring a stopped guest up. */
    private const STARTING_COMMANDS = [
        PowerCommand::START,
        PowerCommand::RESTART,
        PowerCommand::RESET,
        PowerCommand::RESUME,
    ];

    /**
     * The commands Proxmox refuses without quorum. It shuts a guest down for a restart first, and
     * then doesn't start it, so that has to be known before anything is sent.
     */
    private const QUORUM_COMMANDS = [PowerCommand::START, PowerCommand::RESTART];

    /**
     * Seconds to watch the task for a refusal. Proxmox accepts a command for a locked guest and
     * then fails its task at once, so without this the panel reports it as sent and nothing
     * happens.
     */
    private const REFUSAL_WAIT_SECONDS = 1;

    /**
     * @throws GuestMissingException
     * @throws PowerActionInProgressException if another power action is in flight
     * @throws GuestIdentityException if the VM isn't the server's
     * @throws NoQuorumException if Proxmox couldn't start the guest
     * @throws PowerActionRefusedException if Proxmox's task fails right away
     * @throws ServerSuspendedException
     * @throws RequestException
     * @throws ConnectionException
     */
    public function handle(Server $server, PowerCommand $command): void
    {
        if ($server->isSuspended() && in_array($command, self::STARTING_COMMANDS, true)) {
            throw new ServerSuspendedException;
        }

        // Proxmox can hold a start until the restore lets go of the guest, which would run it with
        // the backup's network.
        if ($server->lifecycle === ServerLifecycle::RESTORING_BACKUP
            && in_array($command, self::STARTING_COMMANDS, true)) {
            throw RefusedException::conflict('server_restoring', __('This server is being restored from a backup. You can start it once that finishes.'));
        }

        if ($server->flag_reason === ServerFlagReason::RESTORE_INCOMPLETE
            && in_array($command, self::STARTING_COMMANDS, true)) {
            throw RefusedException::conflict(
                'restore_incomplete',
                __("This server's network and firewall settings couldn't be applied after its last restore, so it can't be started. An administrator can apply them again."),
            );
        }

        // Before Proxmox, whose refusal is a file path on the node.
        if ($server->flag_reason === ServerFlagReason::GUEST_MISSING) {
            throw new GuestMissingException;
        }

        // Claim the per-server lock before touching Proxmox so two concurrent
        // requests can't enqueue conflicting tasks. Throws 409 if held.
        $this->lock->acquire($server, $command);

        try {
            $this->identity->assertNotReplaced($server);

            if (in_array($command, self::QUORUM_COMMANDS, true)) {
                $this->quorum->assertPresent($server->node);
            }

            $upid = $this->client->setServer($server)->send($command);
        } catch (Throwable $e) {
            // The command never landed — free the lock so the user can retry
            // immediately rather than waiting out the TTL.
            $this->lock->release($server);

            throw $e;
        }

        // Record the task the command spawned so the lock clears when Proxmox
        // reports it finished, rather than only when the TTL fires.
        $this->lock->attachTask($server, $upid);

        $task = $upid === null ? null : $this->tasks->await($server->node, $upid, self::REFUSAL_WAIT_SECONDS);
        $reason = $task === null ? null : $this->tasks->failureReason($task);

        if ($reason !== null) {
            $this->lock->release($server);

            throw new PowerActionRefusedException($reason);
        }

        // A server built without being started has not run its provisioner
        // scripts yet, so their timeout starts here rather than at the build.
        if (in_array($command, [PowerCommand::START, PowerCommand::RESTART, PowerCommand::RESET], true)) {
            ProvisioningRun::startClockFor($server);
        }
    }
}
