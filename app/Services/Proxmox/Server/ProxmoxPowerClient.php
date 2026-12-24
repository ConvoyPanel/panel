<?php

namespace App\Services\Proxmox\Server;

use App\Enums\Server\PowerCommand;
use App\Exceptions\Http\Server\NetworkPendingException;
use App\Exceptions\Proxmox\RequestException;
use App\Services\Proxmox\ProxmoxClient;
use App\Services\Servers\UnfinishedMigrationService;
use Illuminate\Http\Client\ConnectionException;

class ProxmoxPowerClient extends ProxmoxClient
{
    /**
     * Seconds Proxmox gives the guest to shut down, for a shutdown and for a restart. When they run
     * out it stops waiting and leaves the guest as it is. It holds the guest's lock meanwhile.
     */
    public const SHUTDOWN_TIMEOUT = 300;

    /**
     * Issue the command and return the UPID of the Proxmox task it spawned, so
     * the caller can track the action to completion.
     *
     * Every start goes through here, so this is where a guest that has the network of a node it
     * left is kept off.
     *
     * @throws NetworkPendingException
     * @throws RequestException
     * @throws ConnectionException
     */
    public function send(PowerCommand $action): ?string
    {
        if ($action->startsGuest() && $this->server !== null && UnfinishedMigrationService::mustStayOff($this->server)) {
            throw new NetworkPendingException;
        }

        // I added this because I don't like the naming scheme Proxmox has
        $parsedAction = match ($action) {
            PowerCommand::RESTART => 'reboot',
            PowerCommand::RESET => 'reset',
            PowerCommand::RESUME => 'resume',
            PowerCommand::SHUTDOWN => 'shutdown',
            PowerCommand::START => 'start',
            PowerCommand::KILL => 'stop',
            PowerCommand::SUSPEND => 'suspend',
        };

        $response = $this->getHttpClientWithParams([
            'action' => $parsedAction,
        ])
            ->post('/api2/json/nodes/{node}/qemu/{server}/status/{action}', [
                ...match ($action) {
                    PowerCommand::RESTART, PowerCommand::SHUTDOWN => ['timeout' => self::SHUTDOWN_TIMEOUT],
                    PowerCommand::START, PowerCommand::KILL => ['timeout' => 30],
                    // These take no timeout, and Proxmox refuses a parameter it doesn't know. An
                    // empty body would be sent as a list, which it can't read.
                    PowerCommand::RESET, PowerCommand::RESUME, PowerCommand::SUSPEND => ['skiplock' => false],
                },
            ])
            ->json();

        $upid = $this->getData($response);

        return is_string($upid) ? $upid : null;
    }

    /**
     * Shut the guest down through ACPI or its guest agent, and have Proxmox
     * kill it if it hasn't stopped after $timeout seconds. One task does both,
     * so the returned UPID ends once the guest is stopped either way.
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    public function shutDownOrKill(int $timeout): ?string
    {
        $response = $this->getHttpClientWithParams()
            ->post('/api2/json/nodes/{node}/qemu/{server}/status/shutdown', [
                'timeout' => $timeout,
                'forceStop' => true,
            ])
            ->json();

        $upid = $this->getData($response);

        return is_string($upid) ? $upid : null;
    }
}
