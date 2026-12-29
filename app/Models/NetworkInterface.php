<?php

namespace App\Models;

use App\Data\Node\Network\NodeAccessData;
use App\Support\VlanTagSet;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Support\Collection;

/**
 * @property int $id
 * @property int $node_id
 * @property string $name
 * @property ?string $description
 * @property bool $is_vlan_aware
 * @property ?int $vlan_tag
 * @property ?string $allowed_vlan_tags
 * @property ?string $sdn_zone
 * @property bool $is_placement_target Whether automatic placement may pick it.
 * @property bool $is_missing A NAT network Convoy made that Proxmox no longer has.
 * @property bool $is_isolated On a NAT network Convoy made: its servers can't reach each other on it.
 * @property bool $is_node_blocked The node's Anchor keeps the servers on it off the node's own ports and its tailnet.
 * @property bool $is_node_block_waiting It will, once no server on it uses the node for DNS.
 * @property array<int, int>|null $node_block_waits Those servers: id => when it was last seen to, as a Unix time. 0 for one that couldn't be read.
 * @property list<string>|null $node_access_allowed Addresses that keep Anchor's port and Proxmox's while it is blocked.
 * @property list<string>|null $node_interfaces The interfaces its servers reach the node through: itself, or one of the node's on a VLAN. Null until the node was read.
 * @property ?int $port_forward_start
 * @property ?int $port_forward_end
 * @property ?int $port_forward_limit
 * @property ?string $public_address
 * @property ?int $servers_count
 * @property Collection<int, AddressBlockGroup> $addressBlockGroups
 * @property Collection<int, Server> $servers
 * @property-read (Pivot&object{vlan_tag: ?int})|null $pivot Present when reached through AddressBlockGroup::networkInterfaces().
 */
class NetworkInterface extends Model
{
    use HasFactory;

    /**
     * Resolved VLAN usage (tag => server count) for this bridge.
     *
     * A declared property rather than an attribute, so Eloquent's `__set` never
     * sees it and it can't be mistaken for a column on save. It only exists so
     * a list can fill it from one batched `vlanUsageFor()` call instead of
     * letting each interface query for itself; leave it null and `vlanUsage()`
     * still answers correctly on its own.
     */
    public ?Collection $resolvedVlanUsage = null;

    /** What the servers on it can reach on the node, in the node's own list (NodeAccessService::describe()). */
    public ?NodeAccessData $nodeAccess = null;

    public $timestamps = false;

    protected $guarded = [
        'id',
    ];

    protected $attributes = [
        'is_vlan_aware' => false,
        'is_placement_target' => true,
        'is_missing' => false,
        'is_isolated' => false,
        'is_node_blocked' => false,
        'is_node_block_waiting' => false,
    ];

    public static array $validationRules = [
        'node_id' => 'required|integer|exists:nodes,id',
        'name' => 'required|string|min:1|max:40',
        'description' => 'nullable|string|max:191',
        'is_vlan_aware' => 'sometimes|boolean',
        'vlan_tag' => 'nullable|integer|min:1|max:4094',
        'port_forward_start' => 'nullable|integer|min:1|max:65535|required_with:port_forward_end',
        'port_forward_end' => 'nullable|integer|min:1|max:65535|required_with:port_forward_start|gte:port_forward_start',
        'port_forward_limit' => 'nullable|integer|min:1|max:65535',
        'public_address' => 'nullable|string|max:255',
        // Off, automatic placement doesn't pick the bridge. It can still be chosen by hand.
        'is_placement_target' => 'sometimes|boolean',
        // Only on a NAT network Convoy made.
        'is_isolated' => 'sometimes|boolean',
    ];

    /**
     * Ports Proxmox and Anchor listen on. A forward on one of them would take
     * the host's own service away, so a forwarding range may not include them.
     *
     * @var list<array{int, int}>
     */
    public const RESERVED_PORTS = [
        [22, 22],       // SSH
        [111, 111],     // rpcbind
        [2115, 2115],   // Anchor
        [3128, 3128],   // spiceproxy
        [5900, 5999],   // VNC consoles
        [8006, 8006],   // pveproxy
        [60000, 60050], // live migration
    ];

    protected function casts(): array
    {
        return [
            'is_vlan_aware' => 'boolean',
            'is_placement_target' => 'boolean',
            'is_missing' => 'boolean',
            'is_isolated' => 'boolean',
            'is_node_blocked' => 'boolean',
            'is_node_block_waiting' => 'boolean',
            'node_block_waits' => 'array',
            'node_access_allowed' => 'array',
            'node_interfaces' => 'array',
            'vlan_tag' => 'integer',
            'port_forward_start' => 'integer',
            'port_forward_end' => 'integer',
            'port_forward_limit' => 'integer',
        ];
    }

    /**
     * Whether Convoy created this bridge as an SDN NAT network, and so removes
     * it from Proxmox when the interface is deleted.
     */
    public function isManagedNat(): bool
    {
        return $this->sdn_zone !== null;
    }

    public function forwardsPorts(): bool
    {
        return $this->port_forward_start !== null && $this->port_forward_end !== null;
    }

    /**
     * @return BelongsTo<Node, $this>
     */
    public function node(): BelongsTo
    {
        return $this->belongsTo(Node::class);
    }

    /**
     * Servers attached to this interface. The FK is `nullOnDelete`, so a
     * deleted interface leaves its servers behind unattached rather than
     * cascading — this counts only what is currently on the bridge.
     *
     * @return HasMany<Server, $this>
     */
    public function servers(): HasMany
    {
        return $this->hasMany(Server::class);
    }

    /**
     * VLANs declared on this bridge. Declaration is independent of use — a
     * freshly configured trunk can have VLANs with no servers on them yet.
     *
     * @return HasMany<Vlan, $this>
     */
    public function vlans(): HasMany
    {
        return $this->hasMany(Vlan::class);
    }

    /**
     * The tags this bridge lets through, or null when it isn't VLAN-aware.
     * Both come from Proxmox when it lists the bridge (see BridgeSyncService).
     */
    public function allowedVlanTags(): ?VlanTagSet
    {
        return $this->is_vlan_aware
            ? VlanTagSet::parse($this->allowed_vlan_tags)
            : null;
    }

    /** Whether a server on this bridge can be on VLAN $tag. */
    public function carriesVlan(int $tag): bool
    {
        return $this->allowedVlanTags()?->contains($tag) ?? false;
    }

    /**
     * How many servers resolve to each tag on this bridge, keyed by tag.
     *
     * A server with a null `vlan_tag` inherits the bridge default, so the
     * grouping has to be on the resolved value — grouping on
     * `servers.vlan_tag` alone would file those under "untagged" while Proxmox
     * has them on the bridge's tag.
     *
     * A bridge that isn't VLAN-aware is counted too. Its servers normally have
     * no tag, but one that Proxmox stopped reporting as VLAN-aware keeps the
     * tags its servers had, and those are the servers to show as stranded.
     *
     * @return Collection<int, int>
     */
    public function vlanUsage(): Collection
    {
        return $this->resolvedVlanUsage
            ??= static::vlanUsageFor([$this])->get($this->id) ?? collect();
    }

    /**
     * Gives each bridge of a list its counts, so that none asks for its own
     * while the list is being built.
     *
     * @param  iterable<NetworkInterface>  $interfaces
     */
    public static function loadVlanUsage(iterable $interfaces): void
    {
        $usage = self::vlanUsageFor($interfaces);

        foreach ($interfaces as $interface) {
            $interface->resolvedVlanUsage = $usage->get($interface->id) ?? collect();
        }
    }

    /**
     * The same counts for many bridges in one query, since a node's whole
     * interface list needs them at once.
     *
     * The `COALESCE` is what resolves inheritance, and filtering on it (rather
     * than on `servers.vlan_tag`) is also what keeps a pure trunk's untagged
     * servers out: with no bridge default to fall back to, they coalesce to
     * null and drop away.
     *
     * @param  iterable<NetworkInterface>  $interfaces
     * @return Collection<int, Collection<int, int>> interface id => tag => count
     */
    public static function vlanUsageFor(iterable $interfaces): Collection
    {
        $ids = collect($interfaces)->pluck('id');

        if ($ids->isEmpty()) {
            return collect();
        }

        return Server::query()
            ->join(
                'network_interfaces',
                'servers.network_interface_id',
                '=',
                'network_interfaces.id',
            )
            ->whereIn('network_interfaces.id', $ids)
            ->selectRaw('network_interfaces.id as interface_id')
            ->selectRaw('COALESCE(servers.vlan_tag, network_interfaces.vlan_tag) as resolved_tag')
            ->selectRaw('COUNT(*) as total')
            ->whereRaw('COALESCE(servers.vlan_tag, network_interfaces.vlan_tag) IS NOT NULL')
            ->groupBy('network_interfaces.id', 'resolved_tag')
            // Plain rows, not Servers: `resolved_tag` and `total` are products of the GROUP BY
            // and no server has either, so hydrating models would only misdescribe them.
            ->toBase()
            ->get()
            ->groupBy('interface_id')
            ->map(fn (Collection $rows) => $rows->mapWithKeys(
                fn ($row): array => [(int) $row->resolved_tag => (int) $row->total],
            ));
    }

    /**
     * @return BelongsToMany<AddressBlockGroup, $this>
     */
    public function addressBlockGroups(): BelongsToMany
    {
        return $this->belongsToMany(
            AddressBlockGroup::class,
            'address_block_group_to_network_interface',
            'network_interface_id',
            'address_block_group_id'
        )->withPivot('vlan_tag');
    }

    /**
     * The VLAN a server's traffic carries on this bridge: its own tag, or the bridge's default.
     * Null on a bridge that isn't VLAN-aware, where nothing is tagged.
     */
    public function effectiveVlanTag(?int $serverTag): ?int
    {
        return $this->is_vlan_aware ? ($serverTag ?? $this->vlan_tag) : null;
    }

    /**
     * The pools that give addresses to a server on this bridge with this tag of its own: those
     * attached for any VLAN, and those attached for the server's VLAN.
     *
     * @return BelongsToMany<AddressBlockGroup, $this>
     */
    public function poolsServing(?int $serverTag): BelongsToMany
    {
        $tag = $this->effectiveVlanTag($serverTag);

        return $this->addressBlockGroups()->where(fn ($query) => $query
            ->whereNull('address_block_group_to_network_interface.vlan_tag')
            ->when($tag !== null, fn ($query) => $query->orWhere('address_block_group_to_network_interface.vlan_tag', $tag)));
    }

    public function getRouteKeyName(): string
    {
        return 'id';
    }
}
