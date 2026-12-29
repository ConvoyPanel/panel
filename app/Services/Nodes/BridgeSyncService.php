<?php

namespace App\Services\Nodes;

use App\Data\Node\Network\NodeBridgeData;
use App\Models\NetworkInterface;
use App\Models\Node;
use App\Services\Proxmox\Node\ProxmoxNetworkClient;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Keeps each saved interface's VLAN mode in step with the bridge Proxmox
 * reports: whether it is VLAN-aware, and which tags it lets through.
 *
 * Proxmox is the source for both whenever it lists the bridge. A bridge it
 * doesn't list, such as one in a file `/etc/network/interfaces` sources, keeps
 * whatever the admin set.
 *
 * Only those two columns change. A sync never clears a server's tag or a
 * declared VLAN and never rewrites a guest's NIC: a bridge that stopped being
 * VLAN-aware, or stopped allowing a tag, is shown on the node's Network page
 * with the servers still on it.
 */
class BridgeSyncService
{
    public function __construct(private ProxmoxNetworkClient $client) {}

    /**
     * Read the node's bridges and bring every saved interface on it up to
     * date. Throws when the node can't be read.
     *
     * @return Collection<int, NodeBridgeData>
     */
    public function sync(Node $node): Collection
    {
        $bridges = $this->client->setNode($node)->getBridges();

        $this->apply($node, $bridges);

        return $bridges;
    }

    /**
     * Bring the node's saved interfaces up to date with bridges already read.
     *
     * @param  Collection<int, NodeBridgeData>  $bridges
     */
    public function apply(Node $node, Collection $bridges): void
    {
        $byName = $bridges->keyBy('name');

        $node->networkInterfaces()->get()->each(function (NetworkInterface $interface) use ($byName): void {
            $bridge = $byName->get($interface->name);

            if ($bridge instanceof NodeBridgeData) {
                $this->fill($interface, $bridge);
            }

            // Only the networks Convoy made. Proxmox leaves a bridge defined in
            // a file /etc/network/interfaces sources out of this list, and that
            // one works.
            if ($interface->isManagedNat()) {
                $interface->update(['is_missing' => $bridge === null]);
            }
        });
    }

    /**
     * Note NAT networks the node has lost, which joining a cluster does to all
     * of them. A node without any isn't asked, and one that can't be read keeps
     * what was last seen.
     */
    public function checkNatNetworks(Node $node): void
    {
        if (! $node->networkInterfaces()->whereNotNull('sdn_zone')->exists()) {
            return;
        }

        try {
            $this->sync($node);
        } catch (Throwable $e) {
            Log::warning('Could not read the bridges on a node to check its NAT networks.', [
                'node_id' => $node->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * The bridge called $name as the node reports it, or null when the node
     * doesn't list it or couldn't be read. A check that depends on the bridge
     * goes on with what Convoy has saved rather than fail because Proxmox
     * didn't answer.
     */
    public function find(Node $node, string $name): ?NodeBridgeData
    {
        try {
            $bridges = $this->client->setNode($node)->getBridges();
        } catch (Throwable $e) {
            Log::warning('Could not read the bridges on a node to check its VLAN settings.', [
                'node_id' => $node->id,
                'error' => $e->getMessage(),
            ]);

            return null;
        }

        $bridge = $bridges->firstWhere('name', $name);

        return $bridge instanceof NodeBridgeData ? $bridge : null;
    }

    /**
     * Bring one interface up to date before a check that depends on it.
     * Returns the bridge as the node reports it, or null when it doesn't list
     * it or couldn't be read, which leaves the interface as it was.
     */
    public function refresh(NetworkInterface $interface): ?NodeBridgeData
    {
        /** @var Node $node */
        $node = $interface->node;
        $bridge = $this->find($node, $interface->name);

        if ($bridge !== null) {
            $this->fill($interface, $bridge);
        }

        return $bridge;
    }

    private function fill(NetworkInterface $interface, NodeBridgeData $bridge): void
    {
        $interface->fill([
            'is_vlan_aware' => $bridge->isVlanAware,
            'allowed_vlan_tags' => $bridge->allowedVlanTags,
        ]);

        if (! $interface->isDirty()) {
            return;
        }

        Log::info('A bridge\'s VLAN settings changed in Proxmox.', [
            'network_interface_id' => $interface->id,
            'name' => $interface->name,
            'changed' => $interface->getDirty(),
        ]);

        $interface->save();
    }
}
