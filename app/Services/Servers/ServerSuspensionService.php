<?php

namespace App\Services\Servers;

use App\Enums\Server\PowerCommand;
use App\Enums\Server\PowerState;
use App\Enums\Server\ServerFlagReason;
use App\Enums\Server\ServerLifecycle;
use App\Enums\Server\SuspensionAction;
use App\Enums\Webhook\WebhookEvent;
use App\Exceptions\Http\Server\GuestIdentityException;
use App\Exceptions\Http\Server\NetworkPendingException;
use App\Exceptions\Http\Server\ServerUnavailableException;
use App\Exceptions\Proxmox\RequestException;
use App\Jobs\Server\ReadGuestStateJob;
use App\Models\ProvisioningRun;
use App\Models\Server;
use App\Models\User;
use App\Services\Nodes\NodeChangePause;
use App\Services\Proxmox\Server\ProxmoxPowerClient;
use App\Services\Proxmox\Server\ProxmoxServerClient;
use App\Services\Servers\Power\ServerPowerLockService;
use App\Services\Webhooks\WebhookDispatcher;
use App\Traits\HandlesProxmoxErrors;
use Exception;
use Illuminate\Http\Client\ConnectionException;

class ServerSuspensionService
{
    use HandlesProxmoxErrors;

    /** What a suspension writes, and what is put back when it fails. */
    private const ATTRIBUTES = [
        'suspended_at', 'suspension_reason', 'suspended_by', 'is_suspended_with_owner', 'is_started_on_unsuspend',
    ];

    public function __construct(
        private ProxmoxPowerClient $powerClient,
        private ProxmoxServerClient $serverClient,
        private ConsoleCloser $consoles,
        private GuestIdentityService $identity,
        private ServerPowerLockService $powerLock,
        private NodeChangePause $pause,
        private WebhookDispatcher $webhooks,
    ) {}

    /**
     * Suspend or unsuspend a server.
     *
     * Writes `suspended_at` only. The server's lifecycle is left exactly where it was, so an
     * install that was in flight when the suspension landed is still an install when it is
     * lifted -- the old single-column scheme had to overwrite the stage and guess `ready` on
     * the way back.
     *
     * Lifting a suspension starts the guest only if it was running when it was suspended, or if
     * its install was going to start it. A stop Proxmox accepts can still fail, for a guest a
     * backup has locked say, and {@see SuspensionEnforcer} stops the guest again after that.
     *
     * @param  ?string  $reason  Shown to the server's owner.
     * @param  ?User  $by  Who suspended it, for the admins. Null for an integration.
     */
    public function toggle(
        Server $server,
        SuspensionAction $action = SuspensionAction::SUSPEND,
        ?string $reason = null,
        ?User $by = null,
    ): void {
        $isSuspending = $action === SuspensionAction::SUSPEND;

        // Nothing needs to happen if we're suspending a server that is already suspended, or
        // unsuspending one that isn't.
        if ($isSuspending === $server->isSuspended()) {
            // Said again with a reason, the reason is what's new.
            if ($isSuspending && $reason !== null) {
                $server->update(['suspension_reason' => $reason]);
            }

            return;
        }

        $previous = $server->only(self::ATTRIBUTES);
        $wasStartedOnUnsuspend = $server->is_started_on_unsuspend;

        // Lifted by hand or with the account, a server is no longer suspended for its owner.
        $server->update([
            'suspended_at' => $isSuspending ? now() : null,
            'suspension_reason' => $isSuspending ? $reason : null,
            'suspended_by' => $isSuspending ? $by?->id : null,
            ...($isSuspending ? [] : ['is_suspended_with_owner' => false]),
        ]);

        try {
            $isSuspending ? $this->stop($server) : $this->start($server, $wasStartedOnUnsuspend);
        } catch (Exception $exception) {
            // Restore the timestamp we replaced rather than recomputing it: on a failed
            // unsuspend that puts the original suspension time back, instead of silently
            // resetting the clock to now.
            $server->update($previous);

            throw $exception;
        }

        if ($isSuspending) {
            $this->consoles->forServer($server);
        }

        $isSuspending
            ? $this->webhooks->notify(WebhookEvent::SERVER_SUSPENDED, $server, ['reason' => $reason])
            : $this->webhooks->notify(WebhookEvent::SERVER_UNSUSPENDED, $server);
    }

    /**
     * @throws RequestException
     * @throws ConnectionException
     */
    private function stop(Server $server): void
    {
        // Nothing on the node yet. The install's start step sees the suspension and leaves the
        // guest off.
        if (! $server->isInstalled()) {
            $server->update(['is_started_on_unsuspend' => false]);

            return;
        }

        try {
            $this->identity->assertNotReplaced($server);

            $isRunning = $this->serverClient->setServer($server)->getState()->powerState !== PowerState::STOPPED;

            $server->update(['is_started_on_unsuspend' => $isRunning]);

            // A shutdown that waits for the guest would keep Proxmox from stopping it for minutes.
            $this->powerLock->endWait($server);

            // Sent to a stopped guest too: one a backup has locked can read as stopped while it
            // is being brought up, and stopping a stopped guest does nothing.
            ReadGuestStateJob::afterCommand($server, $this->powerClient->setServer($server)->send(PowerCommand::KILL));
        } catch (GuestIdentityException) {
            // Another guest has the VMID, so there is nothing of this server's to stop.
            $server->update(['is_started_on_unsuspend' => false]);
        } catch (RequestException $e) {
            if (! $this->isNonexistentVMError($e)) {
                throw $e;
            }

            $this->logSwallowedNonexistentVM($server, 'suspend');
            $server->update(['is_started_on_unsuspend' => false]);
        }
    }

    /**
     * @throws NetworkPendingException when it moved and its VM has the old network
     * @throws ServerUnavailableException while the server is being moved
     * @throws RequestException
     * @throws ConnectionException
     */
    private function start(Server $server, ?bool $isStarted): void
    {
        $server->update(['is_started_on_unsuspend' => null]);

        // An install still going starts the guest itself. What a failed install or a failed deletion
        // left isn't a server that can run.
        if ($isStarted === false || ! $server->hasGuest() || $server->lifecycle->isBeingDeleted()) {
            return;
        }

        // Refused rather than skipped: the move may have found the server off, and then nothing
        // starts it afterwards.
        if ($server->lifecycle === ServerLifecycle::MIGRATING) {
            throw new ServerUnavailableException($server, isForSuspension: false);
        }

        if (UnfinishedMigrationService::mustStayOff($server)) {
            throw new NetworkPendingException;
        }

        // A restored guest has the backup's network settings until its own are applied.
        if ($server->lifecycle === ServerLifecycle::RESTORING_BACKUP
            || $server->flag_reason === ServerFlagReason::RESTORE_INCOMPLETE) {
            return;
        }

        try {
            $this->identity->assertNotReplaced($server);
        } catch (GuestIdentityException) {
            return;
        }

        // What comparing a restored backup leads to: the server was unsuspended after the backup
        // was made, so it runs already. One that has to be started waits until the pause ends.
        if ($this->pause->isActive()
            && $this->serverClient->setServer($server)->getState()->powerState === PowerState::RUNNING) {
            return;
        }

        ReadGuestStateJob::afterCommand($server, $this->powerClient->setServer($server)->send(PowerCommand::START));
        ProvisioningRun::startClockFor($server);
    }
}
