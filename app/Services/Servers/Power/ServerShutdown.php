<?php

namespace App\Services\Servers\Power;

use App\Enums\Server\PowerCommand;
use App\Enums\Server\PowerState;
use App\Exceptions\Http\Server\PowerActionInProgressException;
use App\Exceptions\Http\Server\PowerActionRefusedException;
use App\Exceptions\Proxmox\RequestException;
use App\Exceptions\Service\Server\ServerStillRunningException;
use App\Models\Server;
use App\Services\Proxmox\Server\ProxmoxServerClient;
use App\Services\Servers\SendServerPowerCommand;
use Illuminate\Http\Client\ConnectionException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Shuts a server down for something that needs it off, a restore say.
 *
 * It's the shutdown its owner can ask for: Proxmox gives the guest five minutes, the server's page
 * shows the wait, and Force off ends it early. Nothing is forced otherwise.
 */
class ServerShutdown
{
    public function __construct(
        private SendServerPowerCommand $power,
        private ServerPowerLockService $lock,
        private ProxmoxServerClient $client,
    ) {}

    /**
     * Ask the guest to shut down, unless it is off or on its way there.
     *
     * @throws PowerActionInProgressException while it's starting or restarting
     * @throws HttpException if Proxmox can't be asked for another reason
     * @throws RequestException
     * @throws ConnectionException
     */
    public function begin(Server $server): void
    {
        $state = $this->client->setServer($server)->getState();
        $pending = $this->lock->resolve($server, $state)?->command;

        if ($pending === PowerCommand::SHUTDOWN || $pending === PowerCommand::KILL
            || ($pending === null && $state->powerState === PowerState::STOPPED)) {
            return;
        }

        $this->power->handle($server, PowerCommand::SHUTDOWN);
    }

    /**
     * Whether the guest is off. Asked every few seconds, by a job that releases itself.
     *
     * @throws ServerStillRunningException if it didn't shut down in time
     * @throws PowerActionRefusedException if the shutdown failed before that
     * @throws RequestException
     * @throws ConnectionException
     */
    public function isOff(Server $server): bool
    {
        $state = $this->client->setServer($server)->getState();
        $pending = $this->lock->resolve($server, $state);

        if ($pending !== null) {
            return false;
        }

        if ($state->powerState === PowerState::STOPPED) {
            return true;
        }

        $result = $this->lock->result($server);

        throw $result !== null && ! $result->ok && ! $result->timedOut && $result->exitStatus !== null
            ? new PowerActionRefusedException($result->exitStatus)
            : new ServerStillRunningException;
    }
}
