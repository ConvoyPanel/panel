<?php

namespace App\Models;

use App\Casts\StoredDataCast;
use App\Data\Server\OveragePenaltyData;
use App\Enums\Anchor\AnchorMode;
use App\Enums\Anchor\PanelTlsMode;
use App\Enums\Node\ConnectionErrorCode;
use App\Enums\Node\NodeStatus;
use App\Enums\Node\Storage\StorageContentType;
use App\Models\Concerns\AnchorInstallation;
use App\Services\Nodes\NodeAddressMemory;
use App\Services\Nodes\NodeCertificateTrust;
use App\Services\Nodes\NodeChangePause;
use App\Services\Nodes\NodeReachability;
use App\Services\Proxmox\ProxmoxClient;
use App\Support\Anchor\AnchorProtocol;
use App\Support\Anchor\AnchorSnippetProtocol;
use App\Support\NodeTags;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Staudenmeir\EloquentHasManyDeep\HasManyDeep;
use Staudenmeir\EloquentHasManyDeep\HasRelationships;

/**
 * @property ?array<array-key, string> $nameservers For servers built here whose pool sets none.
 * @property int $id
 * @property list<string> $tags
 * @property string $display_name
 * @property string $name
 * @property bool $should_verify_tls
 * @property string|null $tls_ca
 * @property string|null $pending_tls_ca
 * @property Carbon|null $pending_tls_ca_at
 * @property NodeStatus $status
 * @property ConnectionErrorCode|null $status_code
 * @property string|null $status_message
 * @property Carbon|null $last_seen_at
 * @property Carbon|null $status_checked_at
 * @property int $consecutive_failures
 * @property bool|null $has_quorum Whether its side of the cluster has quorum. Null outside a cluster.
 * @property Carbon|null $booted_at As of the last poll.
 * @property array<int, ?int>|null $running_servers The servers that run, by ID, as of the last poll. One that went off within the hour has when that was seen, see {@see MissedStartService}.
 * @property string $fqdn
 * @property ?int $cluster_id
 * @property ?Cluster $cluster
 * @property int $socket_count
 * @property int $core_count
 * @property int $cpu_count
 * @property int $memory
 * @property int $memory_allocated
 * @property int $cpu_allocated
 * @property bool $is_accepting_servers
 * @property ?int $cpu_overallocate
 * @property int $memory_overallocate
 * @property int $disk
 * @property int $disk_allocated
 * @property int $disk_overallocate
 * @property string|null $agent_uuid
 * @property string|null $agent_secret
 * @property string|null $agent_pending_secret Of an enrollment whose Anchor hasn't checked in yet.
 * @property string|null $agent_public_url
 * @property string|null $agent_panel_url_override
 * @property int|null $relay_id
 * @property int|null $agent_enrollment_key_id
 * @property string|null $agent_enrollment_token_hash
 * @property Carbon|null $agent_enrollment_expires_at
 * @property Carbon|null $agent_enrolled_at
 * @property Carbon|null $agent_last_seen_at
 * @property Carbon|null $agent_last_heartbeat_at When it last called the panel itself.
 * @property string|null $agent_heartbeat_url The address it called.
 * @property string|null $agent_version
 * @property int|null $agent_protocol_min
 * @property int|null $agent_protocol_max
 * @property array<int, string>|null $agent_capabilities
 * @property array<string, mixed>|null $agent_reported_facts
 * @property string|null $agent_config_revision
 * @property array{revision: string, message: string, retrying?: bool}|null $agent_config_error
 * @property int $agent_settings_resent How often the settings were sent again after a hand edit on the node.
 * @property array{revision: ?string, refused: list<array{bridge: string, reason: string}>, allowed: list<array{bridge: string, address: string}>, error: ?string}|null $agent_guest_networks What the agent says about the blocks it was sent.
 * @property list<string>|null $network_addresses The addresses the node has itself, as Proxmox lists them.
 * @property list<array{bridge: string, rule: string}>|null $agent_tailnet_exposed Bridges a NAT rule on the node lets into its tailnet as the node. Null when its Anchor can't tell.
 * @property string|null $pve_version
 * @property string|null $pve_update_version The newer Proxmox VE its repositories offer.
 * @property string|null $pve_kernel_update_version The newer kernel they offer.
 * @property string|null $pve_qemu_update_version The newer QEMU they offer.
 * @property int|null $pve_updates_count Packages its repositories have updates for.
 * @property string|null $pve_kernel_version The kernel it runs, such as `7.0.14-34`.
 * @property string|null $pve_kernel_pending_version A newer one that is installed and waits for a restart.
 * @property string|null $pve_qemu_version
 * @property bool|null $pve_has_repository Whether it has a repository that gives it Proxmox updates.
 * @property Carbon|null $pve_checked_at When all of this was read.
 * @property string|null $agent_panel_key The id of the panel key the agent has pinned.
 * @property PanelTlsMode|null $agent_panel_tls_mode
 * @property string|null $agent_panel_certificate_sha256
 * @property ?OveragePenaltyData $overage_penalty
 * @property ?Relay $relay
 * @property-read ?StorageToNode $pivot Present when reached through Storage::nodes().
 */
class Node extends Model
{
    use AnchorInstallation, HasFactory, HasRelationships;

    /**
     * The attributes excluded from the model's JSON form.
     */
    protected $hidden = [
        'agent_secret',
        'agent_pending_secret',
        'agent_enrollment_token_hash',
    ];

    /**
     * Fields that aren't mass assignable
     */
    protected $guarded = ['id', 'created_at', 'updated_at'];

    /** @var array<string, mixed> */
    protected $attributes = [
        'tags' => '[]',
        // The column defaults, so a node made in this request reads them before a refresh.
        'is_accepting_servers' => true,
        'agent_settings_resent' => 0,
    ];

    public static array $validationRules = [
        'display_name' => 'required|string|max:191',
        'name' => 'required|string|max:191',
        'should_verify_tls' => 'sometimes|boolean',
        'tls_ca' => 'sometimes|nullable|string|max:65536',
        'fqdn' => 'required|string|max:191',
        'socket_count' => 'required|integer|min:1',
        'core_count' => 'required|integer|min:1',
        'cpu_count' => 'required|integer|min:1',
        'memory' => 'required|integer',
        'memory_overallocate' => 'required|integer',
        // Percent over the node's threads the vCPUs handed out may reach; null is no limit.
        'cpu_overallocate' => 'sometimes|nullable|integer|min:0|max:10000',
        // Off, nothing new is created on the node or moved to it.
        'is_accepting_servers' => 'sometimes|boolean',
        // What a server built here resolves with when its pool sets none. resolv.conf reads 3.
        'nameservers' => 'sometimes|nullable|array|max:3',
        'nameservers.*' => 'ip',
        // 'network' => ['required', 'string', 'max:191', 'regex:/^\S*$/u'],
        // The agent installed on this host. Every column is nullable and stays
        // that way: a node upgraded from v4 has no agent at all, and inventing
        // one to satisfy a constraint would record a machine that does not exist.
        'agent_uuid' => 'sometimes|nullable|uuid',
        'agent_public_url' => 'sometimes|nullable|url:http,https|max:2048',
        'agent_panel_url_override' => 'sometimes|nullable|url:http,https|max:2048',
        'relay_id' => 'sometimes|nullable|integer|exists:relays,id',
        // Per-node override of the quota-overage penalty; null = inherit the global
        // BandwidthSettings default. See docs/bandwidth-rate-limiting-plan.md §5.
        'overage_penalty' => 'sometimes|nullable|array',
        'overage_penalty.action' => 'required_with:overage_penalty|string|in:throttle,disconnect',
        'overage_penalty.rate' => 'nullable|integer|min:1',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    public static function getRules(): array
    {
        return [...parent::getRules(), ...NodeTags::rules()];
    }

    protected function casts(): array
    {
        return [
            'should_verify_tls' => 'boolean',
            'agent_secret' => 'encrypted',
            'agent_pending_secret' => 'encrypted',
            'agent_enrollment_expires_at' => 'datetime',
            'agent_enrolled_at' => 'datetime',
            'agent_last_seen_at' => 'datetime',
            'agent_last_heartbeat_at' => 'datetime',
            'agent_protocol_min' => 'integer',
            'agent_protocol_max' => 'integer',
            'agent_capabilities' => 'array',
            'tags' => 'array',
            'agent_reported_facts' => 'array',
            'agent_config_error' => 'array',
            'agent_guest_networks' => 'array',
            'agent_tailnet_exposed' => 'array',
            'network_addresses' => 'array',
            'agent_panel_tls_mode' => PanelTlsMode::class,
            'memory' => 'integer',
            'is_accepting_servers' => 'boolean',
            'cpu_overallocate' => 'integer',
            'nameservers' => 'array',
            'overage_penalty' => StoredDataCast::class.':'.OveragePenaltyData::class,
            'status' => NodeStatus::class,
            'status_code' => ConnectionErrorCode::class,
            'last_seen_at' => 'datetime',
            'status_checked_at' => 'datetime',
            'consecutive_failures' => 'integer',
            'agent_settings_resent' => 'integer',
            'has_quorum' => 'boolean',
            'booted_at' => 'datetime',
            'running_servers' => 'array',
            'pve_updates_count' => 'integer',
            'pve_has_repository' => 'boolean',
            'pve_checked_at' => 'datetime',
            'pending_tls_ca_at' => 'datetime',
        ];
    }

    /**
     * How long a recorded status stays trustworthy.
     *
     * `nodes:poll` runs every minute, so this is generous enough to survive a
     * skipped pass or a briefly backed-up queue.
     */
    public const STATUS_TTL_MINUTES = 5;

    /**
     * The stored status, degraded to `unknown` once the last check is too old
     * to stand behind.
     *
     * Without this, an install whose scheduler or queue worker has stopped
     * would keep reporting whatever was true when it last ran — a node could
     * read `online` for weeks after it burned down. A remembered answer is not
     * an observation, and the difference matters most exactly when the
     * monitoring itself is broken.
     */
    public function currentStatus(): NodeStatus
    {
        if (
            $this->status_checked_at === null
            || $this->status_checked_at->lt(now()->subMinutes(self::STATUS_TTL_MINUTES))
        ) {
            return NodeStatus::UNKNOWN;
        }

        return $this->status;
    }

    /**
     * Gets the servers associated with a node.
     */
    /**
     * @return HasMany<Server, $this>
     */
    public function servers(): HasMany
    {
        return $this->hasMany(Server::class);
    }

    /**
     * Gets all the addresses allocated to a node, resolved through the node's
     * network interfaces → address block groups → address blocks.
     */
    public function addresses(): HasManyDeep
    {
        return $this->hasManyDeep(
            Address::class,
            [NetworkInterface::class, 'address_block_group_to_network_interface', AddressBlockGroup::class, AddressBlock::class],
            [
                'node_id',                // network_interfaces.node_id  → nodes.id
                'network_interface_id',   // pivot.network_interface_id  → network_interfaces.id
                'id',                     // address_block_groups.id      ← pivot.address_block_group_id
                'address_block_group_id', // address_blocks.address_block_group_id → address_block_groups.id
                'address_block_id',       // addresses.address_block_id   → address_blocks.id
            ],
            [
                'id',                     // nodes.id
                'id',                     // network_interfaces.id
                'address_block_group_id', // pivot.address_block_group_id
                'id',                     // address_block_groups.id
                'id',                     // address_blocks.id
            ],
        );
    }

    /**
     * @return HasMany<NetworkInterface, $this>
     */
    public function networkInterfaces(): HasMany
    {
        return $this->hasMany(NetworkInterface::class);
    }

    /**
     * The storage scope this node resolves into: its PVE cluster, or its own
     * singleton scope when standalone. Null only before the first successful
     * poll or registration-time resolution.
     */
    /**
     * @return BelongsTo<Cluster, $this>
     */
    public function cluster(): BelongsTo
    {
        return $this->belongsTo(Cluster::class);
    }

    /**
     * Gets the Anchor agent connected with this node.
     */
    /**
     * @return BelongsTo<Anchor, $this>
     */
    /** @return BelongsTo<Relay, $this> */
    public function relay(): BelongsTo
    {
        return $this->belongsTo(Relay::class, 'relay_id');
    }

    /** @return BelongsTo<AnchorEnrollmentKey, $this> */
    public function agentEnrollmentKey(): BelongsTo
    {
        return $this->belongsTo(AnchorEnrollmentKey::class, 'agent_enrollment_key_id');
    }

    public function anchorName(): string
    {
        return $this->display_name;
    }

    public function anchorUuid(): ?string
    {
        return $this->agent_uuid;
    }

    public function anchorSecret(): ?string
    {
        return $this->agent_secret;
    }

    public function anchorPendingSecret(): ?string
    {
        return $this->agent_pending_secret;
    }

    public function anchorEnrolledAt(): ?Carbon
    {
        return $this->agent_enrolled_at;
    }

    public function anchorLastSeenAt(): ?Carbon
    {
        return $this->agent_last_seen_at;
    }

    public function anchorProtocolMin(): ?int
    {
        return $this->agent_protocol_min;
    }

    public function anchorProtocolMax(): ?int
    {
        return $this->agent_protocol_max;
    }

    /** The port Anchor serves on when it serves the node's own certificate. */
    public const AGENT_PORT = 2115;

    /**
     * Where the panel, a relay and other nodes reach this node's agent.
     *
     * The node's own address on Anchor's port unless an override is set. The
     * agent serves the same certificate Proxmox does, so it is verified with the
     * trust Proxmox's own certificate would need. The override is for an agent
     * that sits behind something else (a reverse proxy with a public
     * certificate).
     */
    public function anchorPublicUrl(): ?string
    {
        if (filled($this->agent_public_url)) {
            return $this->agent_public_url;
        }

        if (! $this->hasAnchor() || blank($this->fqdn)) {
            return null;
        }

        return 'https://'.$this->urlHost().':'.self::AGENT_PORT;
    }

    /** Whether the agent is reached at the node's own address rather than an override. */
    public function agentUrlIsDerived(): bool
    {
        return blank($this->agent_public_url);
    }

    /**
     * Whether the panel can call this node's Proxmox API, which it does only
     * through the agent: one is installed, the panel knows where, and it holds
     * an API token to forward the calls with.
     */
    public function proxiesProxmox(): bool
    {
        return $this->hasAnchor()
            && filled($this->anchorPublicUrl())
            && $this->anchorCan(AnchorProtocol::PVE_PROXY_CAPABILITY);
    }

    /**
     * Guzzle options for requests to this node's agent.
     *
     * At the derived address the agent serves the Proxmox certificate. An
     * override points at whatever the operator put in front of it, which is
     * always verified, against the public CAs first.
     *
     * @return array<string, mixed>
     */
    public function anchorHttpOptions(): array
    {
        return $this->agentUrlIsDerived() ? ProxmoxClient::tlsOptions($this) : [];
    }

    /**
     * The client for every call the panel makes to this node, whether Anchor
     * answers it or forwards it to Proxmox. {@see NodeReachability} refuses
     * the call in a web request when the node isn't answering, with a
     * NodeDownException, and {@see NodeChangePause} one that changes something
     * while changes are paused, with a NodeChangesPausedException.
     */
    public function anchorHttp(): PendingRequest
    {
        return Http::withOptions($this->anchorHttpOptions())
            ->connectTimeout(config('convoy.guzzle.connect_timeout'))
            ->withMiddleware(app(NodeChangePause::class)->middleware())
            ->withMiddleware(app(NodeReachability::class)->middleware($this))
            ->withMiddleware(app(NodeAddressMemory::class)->middleware($this))
            ->withMiddleware(app(NodeCertificateTrust::class)->middleware($this));
    }

    /**
     * The cluster CA a relay or another node should trust when it connects to
     * this agent, or null when it serves a public certificate.
     *
     * Sent whether or not the panel verifies this node itself. A relay or a
     * migration destination has no way to skip verification, and without the
     * CA it checks the agent against public roots, which a Proxmox certificate
     * never chains to. So turning verification off for the node used to break
     * its consoles through a relay, and migrations from it.
     */
    public function agentTrustedCa(): ?string
    {
        return app(NodeCertificateTrust::class)->of($this) === NodeCertificateTrust::CLUSTER ? $this->tls_ca : null;
    }

    /**
     * At its own address the agent is told to serve TLS on every interface.
     *
     * Only an agent that reports it can do so: an older build would take the
     * address and ignore the TLS, which puts plain HTTP on a public interface.
     * An agent behind an override keeps whatever it listens on today, because
     * the operator's proxy in front of it depends on that.
     *
     * @return array<string, string>
     */
    public function anchorDeliveredSettings(): array
    {
        $settings = ['panel_url' => $this->anchorPanelUrl().'/'];

        if ($this->agentUrlIsDerived() && $this->anchorCan(AnchorProtocol::REMOTE_CONFIG_CAPABILITY)) {
            $settings['listen_addr'] = '0.0.0.0:'.self::AGENT_PORT;
            $settings['tls'] = 'proxmox';
        }

        return $settings;
    }

    /** @return list<string> */
    public function anchorCapabilities(): array
    {
        return array_values($this->agent_capabilities ?? []);
    }

    public function anchorAppliedRevision(): ?string
    {
        return $this->agent_config_revision;
    }

    public function anchorConfigError(): ?array
    {
        return $this->agent_config_error;
    }

    /** @param  array{revision: string, message: string, retrying?: bool}  $error */
    public function recordAnchorConfigError(array $error): void
    {
        $this->update(['agent_config_error' => $error]);
    }

    protected function anchorSettingsResent(): int
    {
        return $this->agent_settings_resent;
    }

    /**
     * Whether the agent says it applied the settings it has, and isn't serving
     * HTTPS as they ask. Its config file was edited by hand after that.
     */
    public function anchorSettingsDrifted(): bool
    {
        return isset($this->anchorDeliveredSettings()['tls'])
            && $this->anchorSettingsApplied() === true
            && ! $this->anchorCan(AnchorProtocol::TLS_CAPABILITY);
    }

    /** `fqdn` as it goes in a URL: an IPv6 literal needs its brackets. */
    public function urlHost(): string
    {
        return filter_var($this->fqdn, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false
            ? '['.$this->fqdn.']'
            : $this->fqdn;
    }

    public function anchorPanelUrlOverride(): ?string
    {
        return $this->agent_panel_url_override;
    }

    /** A node's installation is always the agent; a relay is never a node. */
    public function anchorMode(): AnchorMode
    {
        return AnchorMode::AGENT;
    }

    /** @param array<string, mixed> $payload */
    public function recordAnchorHeartbeat(array $payload): void
    {
        // Writes the agent's liveness, never the node's. `last_seen_at` and
        // `status` describe whether Proxmox answers, which stays a separate
        // question -- a running daemon on a host whose API is down must not
        // read as a healthy node.
        $this->update([
            'agent_last_seen_at' => now(),
            ...(array_key_exists('heartbeat_url', $payload) ? [
                'agent_last_heartbeat_at' => now(),
                'agent_heartbeat_url' => $payload['heartbeat_url'],
            ] : []),
            'agent_version' => $payload['version'],
            'agent_protocol_min' => $payload['protocol_min'],
            'agent_protocol_max' => $payload['protocol_max'],
            'agent_capabilities' => $payload['capabilities'],
            // Only a pushed heartbeat carries these. A liveness probe stands in
            // for one without them, and must not erase what the last one said.
            ...(array_key_exists('config_revision', $payload) ? [
                'agent_config_revision' => $payload['config_revision'],
                'agent_config_error' => $payload['config_error'] ?? null,
            ] : []),
            ...(array_key_exists('guest_networks', $payload) ? ['agent_guest_networks' => $payload['guest_networks']] : []),
            ...(array_key_exists('tailnet_exposed', $payload) ? ['agent_tailnet_exposed' => $payload['tailnet_exposed']] : []),
            ...(array_key_exists('panel_key', $payload) ? ['agent_panel_key' => $payload['panel_key']] : []),
            ...(array_key_exists('panel_tls_mode', $payload) ? [
                'agent_panel_tls_mode' => $payload['panel_tls_mode'],
                'agent_panel_certificate_sha256' => $payload['panel_certificate_sha256'] ?? null,
            ] : []),
        ]);
    }

    public function anchorPanelKey(): ?string
    {
        return $this->agent_panel_key;
    }

    public function anchorPanelTlsMode(): ?PanelTlsMode
    {
        return $this->agent_panel_tls_mode;
    }

    /**
     * @return BelongsToMany<Storage, $this, StorageToNode>
     */
    public function storages(): BelongsToMany
    {
        return $this->belongsToMany(
            Storage::class,
            'storage_to_node',
            'node_id',
            'storage_id',
        )
            ->using(StorageToNode::class)
            ->withPivot(StorageToNode::PIVOT_COLUMNS);
    }

    /**
     * A storage on this node capable of holding ISOs. Used as the default when
     * uploading a new ISO (the user may override the selection).
     */
    public function isoStorage(): ?Storage
    {
        return $this->storages()->stores(StorageContentType::ISO)->first();
    }

    /**
     * A storage on this node that accepts importable disk images.
     *
     * PVE keeps `import` off by default, so a node having plenty of space is no
     * guarantee it has anywhere an image can land. Callers treat null as "this
     * node cannot take images yet" rather than as an error.
     */
    public function importStorage(): ?Storage
    {
        return $this->storages()->stores(StorageContentType::IMPORT)->first();
    }

    /**
     * Why there is no {@see importStorage()}, and what to change.
     */
    public function importStorageProblem(): string
    {
        return $this->storages()->exists()
            ? __("No storage on :node accepts disk images. Add `Import` to a storage's content types in Proxmox.", ['node' => $this->name])
            : __(":node has no storages in Convoy. Add them on the node's Storages page.", ['node' => $this->name]);
    }

    /**
     * Where this node's provisioner snippets go: a storage with the `snippets`
     * content type, `local` first because every node has one and it is not
     * shared with anything.
     */
    public function snippetStorage(): ?Storage
    {
        return $this->storages()
            ->stores(StorageContentType::SNIPPETS)
            ->orderByRaw("case when storages.name = 'local' then 0 else 1 end")
            ->orderBy('storages.id')
            ->first();
    }

    /** Whether this node's Anchor reports that it can write provisioner snippets. */
    public function canWriteSnippets(): bool
    {
        return in_array(AnchorSnippetProtocol::CAPABILITY, $this->agent_capabilities ?? [], true);
    }

    /**
     * The storages of this node that can hold backups, in the order the operator put them.
     *
     * @return Collection<int, Storage>
     */
    public function backupStorages(): Collection
    {
        return $this->storages()
            ->stores(StorageContentType::BACKUPS)
            ->orderByRaw('storage_to_node.backup_order is null')
            ->orderBy('storage_to_node.backup_order')
            ->orderBy('storages.id')
            ->get();
    }

    /**
     * Whether a backup could be stored at all. Cheaper than backupStorages() when
     * the caller only needs to know that one exists -- the client uses it to
     * disable the create action up front instead of failing the request.
     *
     * Asked once per node: a list of servers shares one Node between those on it, and asks for
     * each.
     */
    public function hasBackupStorage(): bool
    {
        return once(fn () => $this->storages()->stores(StorageContentType::BACKUPS)->exists());
    }

    /** Bytes of memory the node may hand out in all: its own plus the overallocation. */
    public function memoryCeiling(): int
    {
        return (int) floor($this->memory * (1 + $this->memory_overallocate / 100));
    }

    /**
     * vCPUs the node may hand out in all, or null for no limit: its threads plus the
     * overallocation.
     */
    public function cpuCeiling(): ?int
    {
        return $this->cpu_overallocate === null
            ? null
            : (int) floor($this->cpu_count * (1 + $this->cpu_overallocate / 100));
    }

    /**
     * What a list of nodes shows of each. The sums are taken here because the
     * accessors below load every server of every node to add them up.
     *
     * @param  Builder<Node>  $query
     */
    public function scopeForList(Builder $query): void
    {
        $query->with('cluster')
            ->withCount('servers')
            ->withSum('servers as servers_sum_memory', 'memory')
            ->withSum('servers as servers_sum_cpu', 'cpu');
    }

    /**
     * Gets the total memory used from adding up all the associated servers' allocated memory.
     */
    public function getMemoryAllocatedAttribute(): int
    {
        return array_key_exists('servers_sum_memory', $this->attributes)
            ? (int) $this->attributes['servers_sum_memory']
            : $this->servers->sum('memory');
    }

    /** vCPUs handed out to the node's servers. */
    public function getCpuAllocatedAttribute(): int
    {
        return array_key_exists('servers_sum_cpu', $this->attributes)
            ? (int) $this->attributes['servers_sum_cpu']
            : $this->servers->sum('cpu');
    }

    /**
     * The column Laravel should look at for route model binding.
     */
    public function getRouteKeyName(): string
    {
        return 'id';
    }
}
