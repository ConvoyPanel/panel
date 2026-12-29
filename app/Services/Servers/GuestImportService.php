<?php

namespace App\Services\Servers;

use App\Data\Cluster\ServerResourceData;
use App\Data\Server\Import\GuestImportPreviewData;
use App\Data\Server\Import\ImportableGuestData;
use App\Data\Server\Import\ImportableGuestListData;
use App\Data\Server\Import\ImportAddressData;
use App\Data\Server\Import\ImportDiskData;
use App\Data\Server\Import\ImportPreviousServerData;
use App\Data\Server\Import\ImportRefData;
use App\Data\Server\Import\UnreachableScopeData;
use App\Data\Server\Proxmox\Config\DiskData;
use App\Data\Server\Proxmox\Config\IpConfigData;
use App\Data\Server\Proxmox\Config\NetworkDeviceData;
use App\Data\Server\Proxmox\Config\ServerConfigData;
use App\Enums\Network\AddressState;
use App\Enums\Network\AddressStateReason;
use App\Enums\Network\AddressVersion;
use App\Enums\Server\AddressImportVerdict;
use App\Enums\Server\Disk\DiskMediaType;
use App\Enums\Server\ImportBlockReason;
use App\Exceptions\Proxmox\RequestException;
use App\Models\Address;
use App\Models\AddressBlock;
use App\Models\AddressBlockGroup;
use App\Models\NetworkInterface;
use App\Models\Node;
use App\Models\Server;
use App\Models\ServerMigrationTransfer;
use App\Services\Nodes\BridgeSyncService;
use App\Services\Nodes\LostGuestService;
use App\Services\Nodes\NodeChangePause;
use App\Services\Proxmox\Cluster\ProxmoxResourceClient;
use App\Services\Proxmox\Server\ProxmoxConfigClient;
use App\Support\FailureReason;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Importing a guest that already runs on a registered node.
 *
 * The list comes from the `/cluster/resources` the poll already reads; anything
 * there Convoy doesn't own by (cluster, vmid) can be imported. The preview reads
 * one guest's config and says, address by address, what importing it would take.
 *
 * The rule the wizard enforces: an imported server holds every address it uses.
 * A guest whose addresses Convoy can't see (DHCP, `auto`, no `ipconfig0`) can't
 * be imported, and every address it can see is either claimed or removed.
 *
 * Scope: QEMU only, `net0` and `ipconfig0` only, one guest at a time.
 */
class GuestImportService
{
    public function __construct(
        private ProxmoxResourceClient $resources,
        private ProxmoxConfigClient $config,
        private BridgeSyncService $bridges,
        private ServerFirewallService $firewall,
        private LostGuestService $lostGuests,
        private NodeChangePause $pause,
    ) {}

    /**
     * Every guest Convoy can see and doesn't own.
     *
     * One request per scope, not per node: every member of a cluster returns
     * the same `/cluster/resources`, so one reachable member answers for all.
     */
    public function importable(): ImportableGuestListData
    {
        $nodes = Node::query()->with('cluster')->orderBy('name')->get();

        $guests = [];
        $failures = [];
        $answered = [];
        $containerCount = 0;

        foreach ($nodes as $node) {
            $scope = $node->cluster_id !== null && ! $node->cluster->isStandalone()
                ? 'cluster:'.$node->cluster_id
                : 'node:'.$node->id;

            if (isset($answered[$scope])) {
                continue;
            }

            try {
                [$observed, $containers] = $this->resources->setNode($node)->getGuests();
            } catch (RequestException|ConnectionException $e) {
                // Kept against the scope: a cluster whose first member is down
                // but whose second answers is fully covered.
                $failures[$scope] ??= new UnreachableScopeData(
                    nodeId: $node->id,
                    nodeName: $node->name,
                    reason: (string) FailureReason::ofCall($e),
                );

                continue;
            }

            $answered[$scope] = true;
            unset($failures[$scope]);
            $containerCount += $containers;
            $guests = array_merge($guests, $this->unowned($observed, $nodes));
        }

        usort(
            $guests,
            fn (ImportableGuestData $a, ImportableGuestData $b): int => [$a->nodeName, $a->vmid] <=> [$b->nodeName, $b->vmid],
        );

        return new ImportableGuestListData(
            guests: $guests,
            unreachable: array_values($failures),
            containerCount: $containerCount,
        );
    }

    /**
     * Read one guest and work out what importing it would take, without doing
     * any of it.
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    public function preview(Node $node, int $vmid): GuestImportPreviewData
    {
        $stub = $this->stub($node, $vmid);
        $config = $this->config->setServer($stub)->getConfig();

        $net0 = $config->networkDevices->firstWhere('id', 0);
        $net0 = $net0 instanceof NetworkDeviceData ? $net0 : null;
        $ipconfig0 = $config->cloudinit->ipConfigs->get(0);

        $interface = $net0?->bridge === null
            ? null
            : NetworkInterface::query()->where('node_id', $node->id)->where('name', $net0->bridge)->first();

        // A tagged guest needs a VLAN-aware bridge, and the fix for one that
        // isn't is made in Proxmox, so read it again on every preview.
        $isVlanAwareSetInProxmox = $interface !== null && $net0->vlanTag !== null
            && $this->bridges->refresh($interface) !== null;

        $disks = $this->disks($node, $config);
        $pools = $interface === null
            ? collect()
            : $interface->addressBlockGroups()->orderBy('name')->get();

        [$blockReason, $blockProperties] = $this->blockReason($config, $disks, $ipconfig0, $node, $vmid);

        $uuid = GuestIdentityService::uuidIn(['smbios1' => $config->smbiosConfig]);
        $previous = $this->lostGuests->ownerOf($uuid);

        return new GuestImportPreviewData(
            nodeId: $node->id,
            nodeName: $node->name,
            vmid: $vmid,
            name: $config->name,
            cpuCount: max(1, $config->cpu->coreCount),
            memory: $config->memory,
            digest: $config->digest ?? '',
            smbiosUuid: $uuid,
            previousServer: $previous === null ? null : ImportPreviousServerData::fromModel($previous),
            bridge: $net0?->bridge,
            macAddress: $net0?->macAddress,
            vlanTag: $net0?->vlanTag,
            networkInterfaceId: $interface?->id,
            isInterfaceVlanAware: (bool) $interface?->is_vlan_aware,
            isVlanAwareSetInProxmox: $isVlanAwareSetInProxmox,
            pools: $pools
                ->map(fn (AddressBlockGroup $pool): ImportRefData => new ImportRefData($pool->id, $pool->name))
                ->values()
                ->all(),
            disks: $disks,
            addresses: $this->reconcile($interface, $ipconfig0, $previous),
            extraInterfaces: $config->networkDevices
                ->filter(fn (NetworkDeviceData $device): bool => $device->id !== 0)
                ->sortBy('id')
                ->map(fn (NetworkDeviceData $device): string => 'net'.$device->id)
                ->values()
                ->all(),
            hasDormantFirewallRules: $this->firewall->hasDormantRules($stub, $config),
            tags: ServerTagService::usableTags($config->tags),
            blockReason: $blockReason,
            blockProperties: $blockProperties,
        );
    }

    /**
     * The blocks on $interface's pools that contain $ip.
     *
     * Scoped to the guest's bridge, not the node: after import, every check
     * (placement, migration, the address picker) is per bridge, so a pool on
     * some other bridge of the same node is no path for this guest's traffic.
     *
     * @return Collection<int, AddressBlock>
     */
    public function blocksContaining(?NetworkInterface $interface, string $ip): Collection
    {
        if ($interface === null) {
            return collect();
        }

        $version = $this->versionOf($ip);

        return AddressBlock::query()
            ->whereIn('address_block_group_id', $interface->addressBlockGroups()->pluck('address_block_groups.id'))
            ->with('addressBlockGroup')
            ->orderBy('name')
            ->get()
            ->filter(fn (AddressBlock $block): bool => $block->version === $version && $block->containsAddress($ip))
            ->values();
    }

    /**
     * The addresses of a server that lost its guest, which an import of the guest takes over. With
     * the ones kept for a move, which a panel restored in the middle of it doesn't know has ended.
     *
     * @return Builder<Address>
     */
    public function addressesOf(Server $server): Builder
    {
        return Address::query()->where(fn (Builder $address) => $address
            ->where('server_id', $server->id)
            ->orWhereIn('migration_deployment_id', $server->deployments()->select('id')));
    }

    /**
     * @param  Collection<int, ServerResourceData>  $observed
     * @param  Collection<int, Node>  $nodes
     * @return array<int, ImportableGuestData>
     */
    private function unowned(Collection $observed, Collection $nodes): array
    {
        $byName = $nodes->keyBy('name');

        return $observed
            // Templates are managed as images, not run as servers.
            ->reject(fn (ServerResourceData $guest): bool => $guest->isTemplate)
            ->filter(fn (ServerResourceData $guest): bool => $guest->nodeName !== null && $byName->has($guest->nodeName))
            ->reject(fn (ServerResourceData $guest): bool => $this->isManaged($byName->get($guest->nodeName), $guest->vmid))
            ->map(function (ServerResourceData $guest) use ($byName) {
                $node = $byName->get($guest->nodeName);

                return new ImportableGuestData(
                    nodeId: $node->id,
                    nodeName: $node->name,
                    vmid: $guest->vmid,
                    name: $guest->name,
                    status: $guest->status,
                    cpuCount: $guest->maxCpuCount,
                    memory: $guest->maxMemory,
                    diskSize: $guest->maxDiskSpace,
                    uptimeInSeconds: $guest->uptimeInSeconds,
                    blockReason: $guest->lockStatus === null ? null : ImportBlockReason::Locked,
                    blockProperties: $guest->lockStatus === null ? null : ['lock' => $guest->lockStatus->value],
                );
            })
            ->values()
            ->all();
    }

    /**
     * Whether Convoy has a server for the guest, or is moving one there.
     * (cluster, vmid) is the identity PVE enforces.
     *
     * A panel restored in the middle of a move that has ended since still has the server on its old
     * node. While changes are paused nothing moves, and the guest is the only one the server has.
     */
    private function isManaged(Node $node, int $vmid): bool
    {
        return ! Server::isUniqueVmId($node, $vmid)
            || ServerMigrationTransfer::query()
                ->unfinished()
                ->where('destination_node_id', $node->id)
                ->where('destination_vmid', $vmid)
                ->with('server')
                ->get()
                ->contains(fn (ServerMigrationTransfer $transfer): bool => ! $this->pause->isActive() || ! $this->lostGuests->isLost($transfer->server));
    }

    /**
     * Every address in `ipconfig0`, judged against the guest's bridge, and the others that the
     * server that lost the guest has there.
     *
     * @return array<int, ImportAddressData>
     */
    private function reconcile(?NetworkInterface $interface, ?IpConfigData $ipconfig, ?Server $previous): array
    {
        if ($ipconfig === null) {
            return [];
        }

        $candidates = [];

        foreach ([[$ipconfig->ip, $ipconfig->gateway], [$ipconfig->ip6, $ipconfig->gateway6]] as [$cidr, $gateway]) {
            if (! $this->isStatic($cidr)) {
                continue;
            }

            [$ip, $prefix] = array_pad(explode('/', $cidr, 2), 2, null);

            if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
                continue;
            }

            $default = $this->versionOf($ip) === AddressVersion::IPv6 ? 128 : 32;

            $candidates[] = $this->verdictFor($interface, $ip, (int) ($prefix ?? $default), $gateway, $previous);
        }

        if ($previous === null) {
            return $candidates;
        }

        // `ipconfig0` has the primary ones. A primary one that isn't there was replaced since.
        $others = $this->addressesOf($previous)
            ->whereNotIn('id', array_filter([$previous->primary_ipv4_address_id, $previous->primary_ipv6_address_id]))
            ->whereNotIn('id', array_filter(array_column($candidates, 'addressId')))
            ->orderBy('ip')
            ->get()
            ->map(fn (Address $row): ImportAddressData => $this->verdictFor($interface, $row->ip, $row->prefix_length, null, $previous))
            ->filter(fn (ImportAddressData $address): bool => $address->verdict === AddressImportVerdict::Claim);

        return [...$candidates, ...$others];
    }

    private function verdictFor(?NetworkInterface $interface, string $ip, int $prefixLength, ?string $gateway, ?Server $previous): ImportAddressData
    {
        $make = fn (
            AddressImportVerdict $verdict,
            ?AddressBlock $block = null,
            ?Address $row = null,
            array $candidates = [],
        ): ImportAddressData => new ImportAddressData(
            ip: $ip,
            prefixLength: $prefixLength,
            version: $this->versionOf($ip),
            gateway: $gateway,
            verdict: $verdict,
            block: $block === null ? null : new ImportRefData($block->id, $block->label()),
            pool: $block?->addressBlockGroup === null
                ? null
                : new ImportRefData($block->addressBlockGroup->id, $block->addressBlockGroup->name),
            addressId: $row?->id,
            holder: $row?->server instanceof Server
                ? new ImportRefData($row->server->id, $row->server->name)
                : null,
            candidates: $candidates,
        );

        $covering = $this->blocksContaining($interface, $ip);
        $held = $previous === null ? null : $this->addressesOf($previous)
            ->where('ip', $ip)
            ->whereIn('address_block_id', $covering->pluck('id'))
            ->first();

        if ($held !== null) {
            return $make(AddressImportVerdict::Claim, $covering->firstWhere('id', $held->address_block_id), $held);
        }

        if ($covering->count() > 1) {
            return $make(
                AddressImportVerdict::Ambiguous,
                candidates: $covering
                    ->map(fn (AddressBlock $block): ImportRefData => new ImportRefData($block->id, $block->label()))
                    ->all(),
            );
        }

        if ($covering->isEmpty()) {
            // Inside a block the bridge can't reach is a different, more
            // fixable problem than inside no block at all.
            $version = $this->versionOf($ip);
            $elsewhere = AddressBlock::query()
                ->with('addressBlockGroup')
                ->orderBy('name')
                ->get()
                ->first(fn (AddressBlock $block): bool => $block->version === $version && $block->containsAddress($ip));

            return $elsewhere === null
                ? $make(AddressImportVerdict::Outside)
                : $make(AddressImportVerdict::Unreachable, $elsewhere);
        }

        $block = $covering->first();
        $row = Address::query()
            ->where('address_block_id', $block->id)
            ->where('ip', $ip)
            ->with('server')
            ->first();

        if ($row === null) {
            return $make(AddressImportVerdict::Mint, $block);
        }

        if ($row->state === AddressState::Assigned) {
            return $make(AddressImportVerdict::Conflict, $block, $row);
        }

        if ($row->state === AddressState::Reserved) {
            return $make(
                $row->state_reason === AddressStateReason::System
                    ? AddressImportVerdict::SystemReserved
                    : AddressImportVerdict::AdminReserved,
                $block,
                $row,
            );
        }

        return $make(AddressImportVerdict::Claim, $block, $row);
    }

    /**
     * Every real disk, boot disk first.
     *
     * A real disk is one whose media is `disk` and whose volume isn't the
     * cloud-init drive. The boot disk is the first of them in the boot order,
     * falling back to the largest; the rest follow in interface order.
     *
     * @return array<int, ImportDiskData>
     */
    private function disks(Node $node, ServerConfigData $config): array
    {
        $real = $config->disks
            ->filter(fn (DiskData $disk): bool => $disk->diskMediaType === DiskMediaType::DISK
                && ! Str::contains($disk->volume, 'cloudinit'))
            ->sortBy(fn (DiskData $disk): string => $disk->interface->value, SORT_NATURAL)
            ->values();

        if ($real->isEmpty()) {
            return [];
        }

        $realInterfaces = $real->map(fn (DiskData $disk): string => $disk->interface->value)->all();
        $boot = $config->bootOrder->first(fn (DiskData $disk): bool => in_array($disk->interface->value, $realInterfaces, true))
            ?? $real->sortByDesc(fn (DiskData $disk): int => $disk->size)->first();

        $ordered = $real
            ->sortBy(fn (DiskData $disk): int => $disk->interface->value === $boot->interface->value ? 0 : 1, SORT_REGULAR)
            ->values();

        $storages = $node->storages()->get()->keyBy('name');

        return $ordered
            ->map(function (DiskData $disk) use ($boot, $storages) {
                // A volid is `<storage>:<volume>`; the head is the storage PVE knows.
                $name = Str::before($disk->volume, ':');

                return new ImportDiskData(
                    interface: $disk->interface->value,
                    storageId: $storages->get($name)?->id,
                    storageName: $name,
                    size: $disk->size,
                    isBoot: $disk->interface->value === $boot->interface->value,
                );
            })
            ->all();
    }

    /**
     * @param  array<int, ImportDiskData>  $disks
     * @return array{0: ?ImportBlockReason, 1: ?array<string, mixed>}
     */
    private function blockReason(ServerConfigData $config, array $disks, ?IpConfigData $ipconfig, Node $node, int $vmid): array
    {
        if ($config->isTemplate) {
            return [ImportBlockReason::Template, null];
        }

        if ($config->lockStatus !== null) {
            return [ImportBlockReason::Locked, ['lock' => $config->lockStatus->value]];
        }

        if ($this->isManaged($node, $vmid)) {
            return [ImportBlockReason::VmidTaken, null];
        }

        foreach ($disks as $disk) {
            if ($disk->storageId === null) {
                return [ImportBlockReason::StorageUnknown, ['disk' => $disk->interface, 'storage' => $disk->storageName]];
            }
        }

        if (! $this->hasOnlyStaticAddresses($ipconfig)) {
            return [ImportBlockReason::NoStaticIp, null];
        }

        return [null, null];
    }

    /**
     * True when `ipconfig0` names at least one address and every family it
     * sets is static. A `dhcp` or `auto` family is an address Convoy can't see.
     */
    private function hasOnlyStaticAddresses(?IpConfigData $ipconfig): bool
    {
        if ($ipconfig === null) {
            return false;
        }

        $values = array_values(array_filter([$ipconfig->ip, $ipconfig->ip6], fn ($value): bool => $value !== null && $value !== ''));

        if ($values === []) {
            return false;
        }

        foreach ($values as $value) {
            if (! $this->isStatic($value)) {
                return false;
            }
        }

        return true;
    }

    private function isStatic(?string $cidr): bool
    {
        return $cidr !== null && $cidr !== '' && ! in_array(Str::lower($cidr), ['dhcp', 'auto'], true);
    }

    private function versionOf(string $ip): AddressVersion
    {
        return str_contains($ip, ':') ? AddressVersion::IPv6 : AddressVersion::IPv4;
    }

    /**
     * A throwaway Server carrying only what the config client needs: the vmid
     * in the URL. Never saved.
     */
    private function stub(Node $node, int $vmid): Server
    {
        $server = new Server;
        $server->vmid = $vmid;
        $server->setRelation('node', $node);

        return $server;
    }
}
