<?php

namespace App\Services\Servers;

use App\Data\Server\Migration\MigrationNetworkData;
use App\Enums\Network\AddressVersion;
use App\Exceptions\Service\Address\InsufficientAddressesException;
use App\Models\Address;
use App\Models\AddressBlock;
use App\Models\AddressBlockGroup;
use App\Models\NetworkInterface;
use App\Models\Node;
use App\Models\Server;
use App\Services\Addresses\AddressAllocationService;
use App\Services\Addresses\AddressReachabilityService;
use App\Services\Images\OsProfiles;
use App\Services\Provisioners\ProvisioningService;
use App\Support\NameList;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Collection;

/**
 * Which network on the destination a server goes on, and whether its addresses
 * work there.
 *
 * They do when the bridge is attached to every pool they are from. On any other
 * bridge the server gets new ones from the pools of that bridge, which it has
 * to have enough of.
 */
class MigrationNetworkService
{
    public function __construct(
        private AddressReachabilityService $reachability,
        private AddressAllocationService $allocator,
        private ConnectionInterface $connection,
    ) {}

    /**
     * Every network on the destination. Empty for a server that isn't on one:
     * what its NIC is connected to is outside Convoy, so it is left alone.
     *
     * @return Collection<int, MigrationNetworkData>
     */
    public function options(Server $server, Node $target): Collection
    {
        return $server->networkInterface === null
            ? new Collection
            : $this->on($server, $target)->map(fn (NetworkInterface $interface): MigrationNetworkData => $this->verdict($server, $interface))->values();
    }

    /**
     * The network used when none was picked: one that keeps the addresses, and
     * the one of the same name before any other.
     */
    public function default(Server $server, Node $target): ?MigrationNetworkData
    {
        if ($server->networkInterface === null) {
            return null;
        }

        $interfaces = $this->on($server, $target);

        // Without asking for new addresses, which takes a transaction each.
        $keeping = $interfaces->first(fn (NetworkInterface $interface): bool => $this->keepsAddresses($server, $interface));

        return $keeping === null
            ? $interfaces->lazy()
                ->map(fn (NetworkInterface $interface): MigrationNetworkData => $this->verdict($server, $interface))
                ->first(fn (MigrationNetworkData $option): bool => $option->refusal === null)
            : $this->verdict($server, $keeping);
    }

    /** Why none of the destination's networks takes the server. */
    public function refusalForAll(Server $server, Node $target): string
    {
        $interfaces = $this->on($server, $target);
        $bridge = $server->networkInterface->name;
        $sameName = $interfaces->firstWhere('name', $bridge);

        if ($sameName !== null) {
            $verdict = $this->verdict($server, $sameName);

            return $verdict->missingPools === []
                ? (string) $verdict->refusal
                : __('":bridge" on :target is not attached to :pools. Attach the pool to that bridge, or rename the bridge if it fronts a different network.', [
                    'bridge' => $bridge,
                    'target' => $target->display_name,
                    'pools' => NameList::join(array_map(fn (string $pool): string => '"'.$pool.'"', $verdict->missingPools)),
                ]);
        }

        if ($interfaces->isEmpty()) {
            return __('Convoy knows of no network on :node to put this server on. Add one on its Network page.', ['node' => $target->display_name]);
        }

        // Every network would do if not for this, so it's what has to be fixed.
        $snippets = $this->snippetRefusal($server, $target);

        if ($snippets !== null && $interfaces->contains(fn (NetworkInterface $interface): bool => $this->allocation($server, $interface) !== null)) {
            return $snippets;
        }

        if ($interfaces->every(fn (NetworkInterface $interface): bool => $this->vlanRefusal($server, $interface) !== null)) {
            return __(':node has no bridge that carries VLAN :tag, which this server uses. Make one VLAN-aware in Proxmox and allow that tag.', ['node' => $target->display_name, 'tag' => $server->vlan_tag]);
        }

        if (! $interfaces->contains(fn (NetworkInterface $interface) => $interface->poolsServing($server->vlan_tag)->exists())) {
            return $server->vlan_tag === null
                ? __('No bridge on :node has an address pool for this server. Attach one in IPAM.', ['node' => $target->display_name])
                : __('No bridge on :node has an address pool for VLAN :tag, which this server uses. Attach one in IPAM.', ['node' => $target->display_name, 'tag' => $server->vlan_tag]);
        }

        return $server->vlan_tag === null
            ? __(':target has no bridge named ":source_bridge", and no bridge there has enough free addresses to replace this server\'s.', ['target' => $target->display_name, 'source_bridge' => $bridge])
            : __(':node has no bridge named ":bridge", and no bridge there that carries VLAN :tag has enough free addresses to replace this server\'s.', ['node' => $target->display_name, 'bridge' => $bridge, 'tag' => $server->vlan_tag]);
    }

    public function find(Node $target, int $interfaceId): ?NetworkInterface
    {
        return NetworkInterface::query()
            ->where('is_missing', false)
            ->where('node_id', $target->id)
            ->find($interfaceId);
    }

    /**
     * What the allocator would hand out for the server on a network, without
     * handing it out.
     *
     * Runs the allocator for real inside a transaction and rolls it back, so
     * the preview is the allocator's own answer rather than a second
     * implementation of its rules. Minted rows are undone with it. Nothing is
     * reserved: a concurrent allocation can still take one of these, which is
     * why the commit path allocates again rather than trusting this.
     *
     * @return Collection<int, Address>|null null when the network is short of them
     */
    public function allocation(Server $server, NetworkInterface $interface): ?Collection
    {
        [$ipv4, $ipv6] = $this->versionCounts($server);

        if ($ipv4 === 0 && $ipv6 === 0) {
            return new Collection;
        }

        if ($this->vlanRefusal($server, $interface) !== null) {
            return null;
        }

        $this->connection->beginTransaction();

        try {
            // Touch every accessor the preview reads while the rows still
            // exist, so the rollback cannot pull a lazy load out from under it.
            return $this->allocator->handle($interface->id, $ipv4, $ipv6, $server->vlan_tag)
                ->each(fn (Address $address) => $address->loadMissing('addressBlock.addressBlockGroup'))
                ->values();
        } catch (InsufficientAddressesException) {
            return null;
        } finally {
            $this->connection->rollBack();
        }
    }

    /**
     * Free addresses on a network, enough to replace what the server holds.
     * Runs the real allocator, so what it hands back is what a commit would.
     *
     * @return Collection<int, Address>
     *
     * @throws InsufficientAddressesException
     */
    public function allocate(Server $server, NetworkInterface $interface): Collection
    {
        [$ipv4, $ipv6] = $this->versionCounts($server);

        return $this->allocator->handle($interface->id, $ipv4, $ipv6, $server->vlan_tag);
    }

    public function verdict(Server $server, NetworkInterface $interface): MigrationNetworkData
    {
        $vlan = $this->vlanRefusal($server, $interface);
        $stranded = $vlan === null ? $this->reachability->unreachableGroupsFor($server, $interface) : new Collection;

        return new MigrationNetworkData(
            id: $interface->id,
            name: $interface->name,
            keepsAddresses: $vlan === null && $stranded->isEmpty(),
            missingPools: $stranded->map(fn (AddressBlockGroup $group) => $group->name)->values()->all(),
            freeAddresses: $this->freeAddresses($interface),
            refusal: match (true) {
                $vlan !== null => $vlan,
                $stranded->isEmpty() => null,
                $this->allocation($server, $interface) === null => $this->shortage($server, $interface),
                default => $this->snippetRefusal($server, $interface->node),
            },
        );
    }

    /** Why the network has no addresses for the server. */
    private function shortage(Server $server, NetworkInterface $interface): string
    {
        $tag = $interface->effectiveVlanTag($server->vlan_tag);

        return match (true) {
            $interface->poolsServing($server->vlan_tag)->exists() => __('Not enough free addresses to replace this server\'s.'),
            ! $interface->addressBlockGroups()->exists() => __('No address pool is attached to it.'),
            $tag === null => __('Its address pools are only for servers on a VLAN.'),
            default => __('None of its address pools is for VLAN :tag.', ['tag' => $tag]),
        };
    }

    /**
     * The free addresses of the network's pools, counted for one version: with
     * a /64 beside a /24, the /24 is what runs out. A sparse block has no
     * count, since its addresses only exist once they're handed out.
     */
    private function freeAddresses(NetworkInterface $interface): ?int
    {
        $blocks = AddressBlock::query()
            ->whereIn('address_block_group_id', $interface->addressBlockGroups()->select('address_block_groups.id'))
            ->withAddressStateCounts()
            ->get()
            ->toBase()
            ->reject(fn (AddressBlock $block): bool => $block->isSparse())
            ->groupBy(fn (AddressBlock $block) => $block->version->value);

        return ($blocks->get(AddressVersion::IPv4->value) ?? $blocks->get(AddressVersion::IPv6->value))
            ?->sum(fn (AddressBlock $block): int => (int) $block->getAttribute('available_addresses_count'));
    }

    private function keepsAddresses(Server $server, NetworkInterface $interface): bool
    {
        return $this->vlanRefusal($server, $interface) === null
            && $this->reachability->unreachableGroupsFor($server, $interface)->isEmpty();
    }

    /**
     * The destination's networks in the order one is picked: the same name
     * first, then the ones new servers may go on, then those of the same kind,
     * so a server with a public address doesn't end up behind the node's.
     *
     * @return Collection<int, NetworkInterface>
     */
    private function on(Server $server, Node $target): Collection
    {
        $current = $server->networkInterface;

        return NetworkInterface::query()
            ->where('is_missing', false)
            ->where('node_id', $target->id)
            ->get()
            ->toBase()
            ->each(fn (NetworkInterface $interface) => $interface->setRelation('node', $target))
            ->sortBy(fn (NetworkInterface $interface): array => [
                $interface->name !== $current?->name,
                ! $interface->is_placement_target,
                $interface->forwardsPorts() !== $current?->forwardsPorts(),
                $interface->id,
            ])
            ->values();
    }

    /**
     * Proxmox won't start a tagged guest on a bridge that can't carry its tag.
     * On a bridge of the same name the NIC keeps the tag it has; on another one
     * it is written again.
     */
    private function vlanRefusal(Server $server, NetworkInterface $interface): ?string
    {
        $current = $server->networkInterface;

        $tag = $interface->name === $current?->name
            ? $current->effectiveVlanTag($server->vlan_tag) ?? $server->vlan_tag
            : $server->vlan_tag ?? $interface->vlan_tag;

        return $tag === null || $interface->carriesVlan($tag) ? null : __(
            '":bridge" on :node doesn\'t carry VLAN :tag, which this server uses. Make the bridge VLAN-aware in Proxmox and allow that tag.',
            ['bridge' => $interface->name, 'node' => $interface->node->display_name, 'tag' => $tag],
        );
    }

    /**
     * New addresses make cloud-init set the guest up again unless Convoy can
     * leave a snippet for it. See ProvisioningService::keepFirstBootSetup().
     */
    private function snippetRefusal(Server $server, Node $target): ?string
    {
        $refusal = OsProfiles::isWindows($server->imageDefinition->ostype ?? '')
            ? null
            : ProvisioningService::snippetRefusal($target);

        return $refusal === null ? null : __(":refusal Without it, new addresses would reset the server's password and SSH host keys.", ['refusal' => $refusal]);
    }

    /** @return array{int, int} how many IPv4 and IPv6 addresses the server has */
    private function versionCounts(Server $server): array
    {
        $versions = $server->addresses()->with('addressBlock')->get()->countBy(fn (Address $address) => $address->version->value);

        return [$versions->get(AddressVersion::IPv4->value, 0), $versions->get(AddressVersion::IPv6->value, 0)];
    }
}
