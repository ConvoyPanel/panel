<?php

namespace App\Services\Nodes;

use App\Data\Cluster\ServerResourceData;
use App\Data\Server\Proxmox\Config\IpConfigData;
use App\Exceptions\Proxmox\RequestException as ConvoyRequestException;
use App\Models\Address;
use App\Models\AddressBlock;
use App\Models\Cluster;
use App\Models\Node;
use App\Models\Server;
use App\Models\ServerMigrationTransfer;
use App\Models\UnmanagedGuest;
use App\Services\Proxmox\Server\ProxmoxConfigClient;
use App\Services\Servers\GuestIdentityService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * The VMs on the nodes that the panel has no server for, and the addresses
 * they use.
 *
 * A panel restored from a backup doesn't know the servers created since, and
 * would give their addresses to new ones. One of them can also be the VM of a
 * server that lost its own ({@see LostGuestService}).
 */
class UnmanagedGuestService
{
    /** An address changed in Proxmox is noticed after this long. */
    private const RESCAN_MINUTES = 15;

    public function __construct(
        private ProxmoxConfigClient $config,
        private NodeChangePause $pause,
    ) {}

    /**
     * Record which VMs on the node have no server.
     *
     * @param  Collection<int, ServerResourceData>  $guests  the snapshot `$node` just answered with
     */
    public function record(Node $node, ?Cluster $cluster, Collection $guests): void
    {
        $managed = Server::query()
            ->when(
                $cluster !== null && ! $cluster->isStandalone(),
                fn (Builder $query) => $query->whereHas('node', fn (Builder $q) => $q->where('cluster_id', $cluster->id)),
                fn (Builder $query) => $query->where('node_id', $node->id),
            )
            ->pluck('vmid')
            // The copy a move is making belongs to its server already. While changes are paused nothing
            // moves, and it can be the only VM the server has.
            ->merge($this->pause->isActive() ? [] : ServerMigrationTransfer::query()->unfinished()->where('destination_node_id', $node->id)->pluck('destination_vmid'))
            ->flip();

        $unmanaged = $guests
            // Templates are images, and don't run.
            ->filter(fn (ServerResourceData $guest): bool => $guest->nodeName === $node->name && ! $guest->isTemplate && ! $managed->has($guest->vmid))
            ->keyBy(fn (ServerResourceData $guest): int => $guest->vmid);

        $known = UnmanagedGuest::query()->where('node_id', $node->id)->get()->keyBy('vmid');

        UnmanagedGuest::query()->whereKey($known->diffKeys($unmanaged)->pluck('id'))->delete();

        foreach ($unmanaged as $vmid => $guest) {
            $name = $guest->name === null ? null : Str::limit($guest->name, 180);
            $row = $known->get($vmid);

            if ($row === null) {
                UnmanagedGuest::query()->firstOrCreate(['node_id' => $node->id, 'vmid' => $vmid], ['name' => $name, 'addresses' => []]);
            } elseif ($row->name !== $name) {
                // Perhaps another VM with the same number, so its addresses are read again.
                $row->update(['name' => $name, 'scanned_at' => null]);
            }
        }
    }

    /** Whether the settings of any of them have to be read (again). */
    public function needsScan(Node $node): bool
    {
        return UnmanagedGuest::query()->where('node_id', $node->id)->where($this->due(...))->exists();
    }

    /**
     * Read the UUID and the addresses from their settings, one request per VM.
     *
     * @throws ConnectionException
     */
    public function scan(Node $node): void
    {
        foreach (UnmanagedGuest::query()->where('node_id', $node->id)->where($this->due(...))->orderBy('vmid')->get() as $guest) {
            $stub = new Server;
            $stub->vmid = $guest->vmid;
            $stub->setRelation('node', $node);

            try {
                $config = $this->config->setNode($node)->setServer($stub)->getRawConfig();
                $guest->smbios_uuid = GuestIdentityService::uuidIn($config);
                $guest->addresses = $this->addressesIn($config);
            } catch (ConvoyRequestException) {
                // Deleted since, most likely. The next poll drops it, and until
                // then the addresses read before stay taken.
            }

            $guest->fill(['scanned_at' => now()])->save();
        }
    }

    /**
     * The block's units, as their first address, that one of these VMs has an
     * address in. Only VMs on nodes the block's pool serves count: the same
     * private range on another node's NAT network is another network.
     *
     * @return list<string>
     */
    public function unitsUsedIn(AddressBlock $block): array
    {
        return $this->servedBy($block)
            ->flatMap(fn (UnmanagedGuest $guest) => $guest->addresses)
            ->filter(fn (string $ip): bool => $block->containsAddress($ip))
            ->map(fn (string $ip): ?string => $block->unitContaining($ip))
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    /** The VM outside the panel that already uses the address, or part of it. */
    public function userOf(Address $address): ?UnmanagedGuest
    {
        $block = $address->addressBlock;
        $unit = $block->unitContaining($address->ip);

        return $this->servedBy($block)->first(fn (UnmanagedGuest $guest) => collect($guest->addresses)
            ->contains(fn (string $ip): bool => $block->containsAddress($ip) && $block->unitContaining($ip) === $unit));
    }

    /**
     * @return Collection<int, UnmanagedGuest>
     */
    private function servedBy(AddressBlock $block): Collection
    {
        return UnmanagedGuest::query()
            ->with('node')
            ->whereJsonLength('addresses', '>', 0)
            ->whereIn('node_id', $block->addressBlockGroup->networkInterfaces()->select('network_interfaces.node_id'))
            ->get();
    }

    /** @param  Builder<UnmanagedGuest>  $query */
    private function due(Builder $query): void
    {
        $query->whereNull('scanned_at')->orWhere('scanned_at', '<', now()->subMinutes(self::RESCAN_MINUTES));
    }

    /**
     * @param  array<string, mixed>  $config
     * @return list<string>
     */
    private function addressesIn(array $config): array
    {
        return collect($config)
            ->filter(fn (mixed $value, string $key): bool => is_string($value) && preg_match('/^ipconfig\d+$/', $key) === 1)
            ->map(fn (string $value): IpConfigData => IpConfigData::fromString($value))
            ->flatMap(fn (IpConfigData $ipconfig): array => [$ipconfig->ip, $ipconfig->ip6])
            // `dhcp` and `auto` aren't addresses.
            ->map(fn (?string $cidr): string => explode('/', (string) $cidr, 2)[0])
            ->filter(fn (string $ip): bool => filter_var($ip, FILTER_VALIDATE_IP) !== false)
            ->unique()
            ->values()
            ->all();
    }
}
