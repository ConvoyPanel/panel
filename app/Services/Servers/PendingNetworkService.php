<?php

namespace App\Services\Servers;

use App\Enums\Server\MigrationDisposition;
use App\Exceptions\Proxmox\RequestException;
use App\Exceptions\Service\Anchor\AnchorRequestException;
use App\Exceptions\Service\Provisioner\ProvisioningException;
use App\Models\Deployment;
use App\Models\NetworkInterface;
use App\Models\Server;
use App\Services\Provisioners\ProvisioningService;
use App\Services\Proxmox\Server\ProxmoxConfigClient;
use Illuminate\Http\Client\ConnectionException;

/**
 * Gives the VM of a server that moved the bridge and the addresses the server got on its new node.
 *
 * The two can't change at once: Convoy's side is one transaction, the VM's takes a node that
 * answers. What the VM still lacks is kept on the server in between, because a start would bring
 * it up with the bridge and the address of the node it left. So nothing starts it until then, its
 * node after a reboot included ({@see MigrationOnbootService}).
 */
class PendingNetworkService
{
    public function __construct(
        private ServerNetworkService $network,
        private ProvisioningService $provisioning,
        private ProxmoxConfigClient $config,
    ) {}

    /** Whether a move to `$interface` leaves the VM with a network it can't use there. */
    public static function isChangedBy(Server $server, ?NetworkInterface $interface, ?MigrationDisposition $disposition): bool
    {
        return $disposition === MigrationDisposition::Reallocate
            || ($disposition !== null && self::changesBridge($server, $interface));
    }

    /**
     * Also for a server whose row is on that node already: its VM may not have been connected yet,
     * and the bridge it came from is forgotten.
     */
    public static function changesBridge(Server $server, ?NetworkInterface $interface): bool
    {
        return $interface !== null
            && ($interface->node_id === $server->node_id || $interface->name !== $server->networkInterface?->name);
    }

    /**
     * Writes what is pending. Does nothing for a server without any, and can be repeated.
     *
     * @throws AnchorRequestException
     * @throws ConnectionException
     * @throws ProvisioningException
     * @throws RequestException
     */
    public function write(Server $server): void
    {
        $pending = $server->pending_network;

        if ($pending === null) {
            return;
        }

        if ($pending['changes_addresses']) {
            $deployment = Deployment::find($pending['deployment_id']);

            if ($deployment !== null) {
                $this->provisioning->keepFirstBootSetup($deployment);
            }

            $this->network->syncSettings($server);
        } else {
            // The same addresses, so nothing for cloud-init to do.
            $this->network->connectToBridge($server);
        }

        if ($pending['starts_on_boot']) {
            $this->config->setServer($server)->update(['onboot' => 1]);
        }

        $server->update(['pending_network' => null]);
    }
}
