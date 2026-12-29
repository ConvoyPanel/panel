<?php

namespace App\Models;

use App\Casts\StoredDataCast;
use App\Data\Server\OveragePenaltyData;
use App\Data\Server\ServerAddressChangeData;
use App\Enums\Network\AddressState;
use App\Enums\Server\DeploymentType;
use App\Enums\Server\ServerFlagReason;
use App\Enums\Server\ServerLifecycle;
use App\Jobs\Node\SyncPortForwardsJob;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * @property int $id
 * @property int $user_id
 * @property ?CarbonImmutable $owner_changed_at When the server last changed owner, null when it never has.
 * @property int $node_id
 * @property ?int $network_interface_id
 * @property ?int $image_definition_id The image last installed on it, null when unknown or deleted.
 * @property ?int $image_version_id The build of that image it was installed from.
 * @property int $vmid
 * @property string $uuid
 * @property string $uuid_short
 * @property ?string $smbios_uuid
 * @property ?list<string> $former_smbios_uuids UUIDs its VM had before, by which its older backups are recognized
 * @property string $hostname
 * @property string $name
 * @property ?string $description
 * @property ServerLifecycle $lifecycle
 * @property ?string $external_id
 * @property list<string> $tags What policies can cover it by. Only admins see them.
 * @property list<string> $proxmox_tags The ones of these Convoy put on the guest in Proxmox.
 * @property bool $proxmox_tags_pending The guest in Proxmox doesn't have the latest tags yet.
 * @property ?CarbonImmutable $suspended_at
 * @property ?string $suspension_reason Shown to the owner.
 * @property ?int $suspended_by The admin who suspended it. Null for an integration, or when they are gone.
 * @property-read ?User $suspendedBy
 * @property ?bool $is_started_on_unsuspend
 * @property bool $is_suspended_with_owner
 * @property ?array<string, string|int> $hardware_overrides Proxmox config an operator set after the build. Suspended because its owner's account was, not on its own.
 * @property ?CarbonImmutable $flagged_at
 * @property ?ServerFlagReason $flag_reason
 * @property ?array<string, mixed> $flag_properties
 * @property int $cpu
 * @property int $memory
 * @property int $disk
 * @property int $bandwidth_usage
 * @property int $backup_count_limit
 * @property int $backup_size_limit
 * @property int $bandwidth_limit
 * @property int $bandwidth_level The step its usage was in when last recorded: 0, 80 or 100. See ServerBandwidthNotifier.
 * @property ?list<array{change: string, changed_at: string, from: mixed}> $pending_changes What waits for a restart. See PendingRestartService.
 * @property ?array{deployment_id: int, changes_addresses: bool, starts_on_boot: bool} $pending_network What its VM lacks since a move. See PendingNetworkService.
 * @property int $bandwidth_emailed_level The highest step its owner was emailed about this month.
 * @property ?int $speed_limit
 * @property ?OveragePenaltyData $overage_penalty
 * @property ?int $bandwidth_reset_day
 * @property ?CarbonImmutable $bandwidth_period_started_at When the usage last started over, or null if it counts from the server's creation.
 * @property ?int $vlan_tag
 * @property ?list<string> $host_keys The guest's SSH host keys as its agent last reported them, one `<algorithm> <base64>` line each.
 * @property ?CarbonImmutable $host_keys_fetched_at When they were read. Both are cleared when a rebuild or restore replaces the disk.
 * @property ?ServerAddressChangeData $address_change The addresses and ports moves replaced, until its page's notice is dismissed.
 * @property Node $node
 * @property ?NetworkInterface $networkInterface
 * @property ?ImageDefinition $imageDefinition
 * @property ?ImageVersion $imageVersion
 * @property Storage $storage
 * @property Collection<int, ServerDisk> $disks
 * @property ?ServerDisk $primaryDisk
 * @property ?Address $primaryIPv4Address
 * @property ?Address $primaryIPv6Address
 */
class Server extends Model
{
    use HasFactory;

    public const UPDATED_AT = null;

    protected $guarded = [
        'id',
        'uuid',
        'uuid_short',
        'created_at',
    ];

    /** The column default, so a server made in this request reads it before a refresh. */
    protected $attributes = [
        'lifecycle' => 'ready',
        'is_suspended_with_owner' => false,
        'bandwidth_level' => 0,
        'bandwidth_emailed_level' => 0,
        'tags' => '[]',
        'proxmox_tags' => '[]',
        'proxmox_tags_pending' => false,
    ];

    public static array $validationRules = [
        'name' => 'required|string|min:1|max:40',
        'external_id' => 'sometimes|nullable|string|max:191|unique:servers,external_id',
        'node_id' => 'required|integer|exists:nodes,id',
        'storage_id' => 'required|integer|exists:storages,id',
        'network_interface_id' => 'nullable|integer|exists:network_interfaces,id',
        'image_definition_id' => 'nullable|integer|exists:image_definitions,id',
        'image_version_id' => 'nullable|integer|exists:image_versions,id',
        'user_id' => 'required|integer|exists:users,id',
        'vmid' => 'required|numeric|min:100|max:999999999',
        'hostname' => 'required|string|min:1|max:191',
        'lifecycle' => ['sometimes', 'string', 'in:ready,deferred_os_selection,installing,install_failed,restoring_backup,migrating,migration_failed,deleting,deletion_failed'],
        'suspended_at' => ['sometimes', 'nullable', 'date'],
        'cpu' => 'required|integer|min:1|max:100000',
        'memory' => 'required|integer|min:16777216',
        'disk' => 'required|integer|min:1',
        'bandwidth_usage' => 'sometimes|integer|min:0',
        'backup_count_limit' => 'required|integer|min:-1|max:2147483647',
        'backup_size_limit' => 'required|integer|min:-1',
        'bandwidth_limit' => 'present|integer|min:-1',
        // Persistent NIC speed cap in bytes/s (null = unlimited); the request layer
        // converts the operator's MB/s input. See docs/bandwidth-rate-limiting-plan.md.
        'speed_limit' => 'sometimes|nullable|integer|min:0',
        // Per-server override of the quota-overage penalty; null = inherit. Nested
        // shape is validated where it's exposed (UpdateBuildRequest).
        'overage_penalty' => 'sometimes|nullable|array',
        'overage_penalty.action' => 'required_with:overage_penalty|string|in:throttle,disconnect',
        'overage_penalty.rate' => 'nullable|integer|min:1',
        'bandwidth_reset_day' => 'sometimes|nullable|integer|min:1|max:31',
        'vlan_tag' => 'nullable|integer|min:1|max:4094',
        'hydrated_at' => 'nullable|date',
        'tags' => ['sometimes', 'array'],
    ];

    protected function casts(): array
    {
        return [
            'hardware_overrides' => 'array',
            'former_smbios_uuids' => 'array',
            'lifecycle' => ServerLifecycle::class,
            'owner_changed_at' => 'immutable_datetime',
            'suspended_at' => 'immutable_datetime',
            'is_suspended_with_owner' => 'boolean',
            'is_started_on_unsuspend' => 'boolean',
            'flagged_at' => 'immutable_datetime',
            'flag_reason' => ServerFlagReason::class,
            'flag_properties' => 'array',
            'memory' => 'integer',
            'disk' => 'integer',
            'bandwidth_usage' => 'integer',
            'bandwidth_limit' => 'integer',
            'bandwidth_level' => 'integer',
            'pending_changes' => 'array',
            'pending_network' => 'array',
            'bandwidth_emailed_level' => 'integer',
            'backup_size_limit' => 'integer',
            'speed_limit' => 'integer',
            'overage_penalty' => StoredDataCast::class.':'.OveragePenaltyData::class,
            'address_change' => StoredDataCast::class.':'.ServerAddressChangeData::class,
            'bandwidth_reset_day' => 'integer',
            'bandwidth_period_started_at' => 'immutable_datetime',
            'vlan_tag' => 'integer',
            'host_keys' => 'array',
            'tags' => 'array',
            'proxmox_tags' => 'array',
            'proxmox_tags_pending' => 'boolean',
            'host_keys_fetched_at' => 'immutable_datetime',
        ];
    }

    /**
     * Flag the server for a human. Re-raising the same reason keeps the first
     * timestamp, so the flag says how long the condition has stood, and only
     * refreshes its properties. A different reason replaces it.
     *
     * @param  array<string, mixed>  $properties
     */
    public function raiseFlag(ServerFlagReason $reason, array $properties): void
    {
        if ($this->flag_reason === $reason) {
            if ($this->flag_properties !== $properties) {
                $this->forceFill(['flag_properties' => $properties])->save();
            }

            return;
        }

        $this->forceFill([
            'flagged_at' => now(),
            'flag_reason' => $reason,
            'flag_properties' => $properties,
        ])->save();
    }

    /**
     * Whether a flag puts the node or bridge this row names in doubt. Every
     * Proxmox call is built from them, so network changes and migrations
     * wait until it clears.
     */
    public function placementInDoubt(): bool
    {
        return $this->flagged_at !== null && ($this->flag_reason?->doubtsPlacement() ?? true);
    }

    /**
     * Whether its VM still has the bridge or the addresses of the node it was moved from. It can't
     * be started until PendingNetworkService has written the new ones.
     */
    public function isNetworkPending(): bool
    {
        return $this->pending_network !== null;
    }

    public function clearFlag(): void
    {
        if ($this->flagged_at === null && $this->flag_reason === null) {
            return;
        }

        $this->forceFill(['flagged_at' => null, 'flag_reason' => null, 'flag_properties' => null])->save();
    }

    /**
     * @return BelongsTo<Node, $this>
     */
    public function node(): BelongsTo
    {
        return $this->belongsTo(Node::class);
    }

    /**
     * The image the server was last installed from. Set when an install or
     * reinstall is requested, so it outlives the deployment history.
     *
     * @return BelongsTo<ImageDefinition, $this>
     */
    public function imageDefinition(): BelongsTo
    {
        return $this->belongsTo(ImageDefinition::class);
    }

    /**
     * @return BelongsTo<ImageVersion, $this>
     */
    public function imageVersion(): BelongsTo
    {
        return $this->belongsTo(ImageVersion::class);
    }

    /**
     * @return BelongsTo<NetworkInterface, $this>
     */
    public function networkInterface(): BelongsTo
    {
        return $this->belongsTo(NetworkInterface::class);
    }

    /**
     * The server's primary/boot storage. Expand-first: this column is still the
     * source of truth for the primary disk's storage (the template clone reads
     * it). It is mirrored by the `is_primary` row in {@see disks()}.
     *
     * @return BelongsTo<Storage, $this>
     */
    public function storage(): BelongsTo
    {
        return $this->belongsTo(Storage::class);
    }

    /**
     * All of the server's disks (one primary + zero or more secondary).
     *
     * @return HasMany<ServerDisk, $this>
     */
    public function disks(): HasMany
    {
        return $this->hasMany(ServerDisk::class);
    }

    /**
     * The primary/boot disk row.
     *
     * @return HasOne<ServerDisk, $this>
     */
    public function primaryDisk(): HasOne
    {
        return $this->hasOne(ServerDisk::class)->where('is_primary', true);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function suspendedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'suspended_by');
    }

    /**
     * Scope the query to servers the given user may reach in the client area.
     *
     * This is the single source of truth for client-facing server visibility:
     * the servers they own, plus the ones whose owners shared them. Admin
     * status is deliberately not part of it — the client area shows a user
     * their own servers, not every server on the panel (use the admin area
     * for that).
     *
     * @param  Builder<Server>  $query
     */
    public function scopeOwnedBy(Builder $query, User $user): void
    {
        $query->where(function (Builder $query) use ($user): void {
            $query->where('user_id', $user->id)
                ->orWhereHas('subusers', fn (Builder $subusers) => $subusers->where('user_id', $user->id));
        });
    }

    /**
     * People the owner shared this server with, and what they may do on it.
     *
     * @return HasMany<ServerSubuser, $this>
     */
    public function subusers(): HasMany
    {
        return $this->hasMany(ServerSubuser::class);
    }

    /**
     * This server's grant for one account, or null when they are not a sub-user of it.
     *
     * Memoized per instance: a single request asks this once per policy check, and a form request
     * plus a controller gate is already two.
     *
     * @var array<int, ?ServerSubuser>
     */
    private array $subuserCache = [];

    public function subuserFor(User $user): ?ServerSubuser
    {
        return $this->subuserCache[$user->id] ??= $this->subusers()
            ->where('user_id', '=', $user->id)
            ->first();
    }

    /**
     * @return HasMany<Address, $this>
     */
    /**
     * A deleted server's addresses go back to the pool. The foreign key only nulls
     * `server_id`, and the allocator takes rows by `state`, so an address left "assigned"
     * with no server was never handed out again.
     */
    protected static function booted(): void
    {
        static::updating(function (self $server): void {
            $former = $server->getOriginal('smbios_uuid');

            if ($server->isDirty('smbios_uuid') && $former !== null) {
                $server->rememberFormerGuest($former);
            }
        });

        static::deleting(function (self $server): void {
            $server->addresses()->update([
                'server_id' => null,
                'state' => AddressState::Available,
                'state_reason' => null,
            ]);

            Address::releaseMigrationReservation(
                Address::query()->whereIn('migration_deployment_id', $server->deployments()->select('id'))->pluck('id')->all(),
            );

            if ($server->portForwards()->delete() > 0) {
                dispatch(new SyncPortForwardsJob($server->node_id))->afterCommit();
            }
        });

        // A forward points at the server's node and address, so moving either
        // changes what the node's agent should apply.
        static::updated(function (self $server): void {
            if (! $server->wasChanged(['node_id', 'network_interface_id', 'primary_ipv4_address_id'])) {
                return;
            }

            if (! $server->portForwards()->exists()) {
                return;
            }

            dispatch(new SyncPortForwardsJob($server->node_id))->afterCommit();

            if ($server->wasChanged('node_id') && $server->getOriginal('node_id') !== null) {
                dispatch(new SyncPortForwardsJob((int) $server->getOriginal('node_id')))->afterCommit();
            }
        });
    }

    /**
     * @return HasMany<PortForward, $this>
     */
    public function portForwards(): HasMany
    {
        return $this->hasMany(PortForward::class);
    }

    /**
     * @return HasMany<Address, $this>
     */
    public function addresses(): HasMany
    {
        return $this->hasMany(Address::class);
    }

    /**
     * @return HasMany<Backup, $this>
     */
    public function backups(): HasMany
    {
        return $this->hasMany(Backup::class);
    }

    /**
     * Where the server's next backup goes: the first storage in the node's order that works and
     * has room for one like the last. The first of all when none does, so that the backup says
     * what's wrong with it.
     */
    public function backupStorage(): ?Storage
    {
        $storages = $this->node->backupStorages()->load('nodes');

        return $storages->first(fn (Storage $storage) => $storage->isUsableOn($this->node)
            && $storage->hasRecordedRoom($this->node, $this->expectedBackupSize($storage)))
            ?? $storages->first();
    }

    /** What the server's last backup took on this kind of storage. A backup server only adds what changed. */
    private function expectedBackupSize(Storage $storage): int
    {
        $isFile = $storage->compressesBackups();

        return (int) $this->backups()
            ->successful()
            ->whereHas('storage', fn (Builder $storages) => $isFile
                ? $storages->where(fn (Builder $type) => $type->whereNull('pve_type')->orWhere('pve_type', '!=', 'pbs'))
                : $storages->where('pve_type', 'pbs'))
            ->latest('completed_at')
            ->value($isFile ? 'size' : 'added_size');
    }

    /**
     * @return HasMany<BackupSchedule, $this>
     */
    public function backupSchedules(): HasMany
    {
        return $this->hasMany(BackupSchedule::class);
    }

    /**
     * What this server's owner changed about the admin's backup policies.
     *
     * @return HasMany<BackupPolicyOverride, $this>
     */
    public function backupPolicyOverrides(): HasMany
    {
        return $this->hasMany(BackupPolicyOverride::class);
    }

    /**
     * Its place among servers that move one after another.
     *
     * @return HasOne<QueuedMigration, $this>
     */
    public function queuedMigration(): HasOne
    {
        return $this->hasOne(QueuedMigration::class);
    }

    /**
     * @return HasMany<Deployment, $this>
     */
    public function deployments(): HasMany
    {
        return $this->hasMany(Deployment::class);
    }

    /**
     * @return HasOne<Address, $this>
     */
    public function primaryIPv4Address(): HasOne
    {
        return $this->hasOne(Address::class, 'id', 'primary_ipv4_address_id');
    }

    /**
     * @return HasOne<Address, $this>
     */
    public function primaryIPv6Address(): HasOne
    {
        return $this->hasOne(Address::class, 'id', 'primary_ipv6_address_id');
    }

    /**
     * Every audit entry where this server is the thing that was acted on. Includes actions taken
     * by staff, not just by the owner; see App\Enums\Audit\AuditEvent::visibility() for which of
     * those a non-admin is allowed to see.
     */
    public function auditLogs(): MorphMany
    {
        return $this->morphMany(AuditLog::class, 'subject');
    }

    /**
     * Whether the server has blown its monthly bandwidth quota. A negative
     * `bandwidth_limit` (the -1 sentinel) means unlimited and is never "over".
     */
    public function isOverBandwidthQuota(): bool
    {
        return $this->bandwidth_limit >= 0
            && $this->bandwidth_usage >= $this->bandwidth_limit;
    }

    /**
     * The day-of-month (1-31) the monthly quota resets on, falling back to the
     * server's creation day when no explicit anchor is stored.
     */
    public function bandwidthResetDay(): int
    {
        return $this->bandwidth_reset_day ?? $this->created_at->day;
    }

    /** When `bandwidth_usage` started counting. */
    public function bandwidthPeriodStart(): CarbonImmutable
    {
        return $this->bandwidth_period_started_at ?? $this->created_at->toImmutable();
    }

    /**
     * When it starts over: the first reset day after the period began. A day the month doesn't
     * have, such as the 31st in February, is its last.
     */
    public function bandwidthPeriodEnd(): CarbonImmutable
    {
        $start = $this->bandwidthPeriodStart()->startOfDay();
        $month = $start->startOfMonth();
        $on = fn (CarbonImmutable $month) => $month->setDay(min($this->bandwidthResetDay(), $month->daysInMonth));

        return $on($month)->gt($start) ? $on($month) : $on($month->addMonth());
    }

    /**
     * The same, for the owner to read. One that is due already is closed by the next daily run of
     * ResetUsagesCommand.
     */
    public function bandwidthResetsAt(): CarbonImmutable
    {
        return $this->bandwidthPeriodEnd()->max(CarbonImmutable::tomorrow());
    }

    /**
     * The finished periods, the newest first.
     *
     * @return HasMany<BandwidthPeriod, $this>
     */
    public function bandwidthPeriods(): HasMany
    {
        return $this->hasMany(BandwidthPeriod::class)->orderByDesc('ended_at')->orderByDesc('id');
    }

    /** @return HasOne<BandwidthPeriod, $this> */
    public function lastBandwidthPeriod(): HasOne
    {
        return $this->hasOne(BandwidthPeriod::class)->ofMany(['ended_at' => 'max', 'id' => 'max']);
    }

    public function isInstalled(): bool
    {
        return $this->lifecycle->isInstalled();
    }

    /**
     * Whether the server has a guest on its node that a change can be written to. Before its
     * first install, and after an install that failed, the next build makes the guest again
     * from the server's own settings, so the change only has to be saved.
     */
    public function hasGuest(): bool
    {
        return $this->isInstalled() && $this->lifecycle !== ServerLifecycle::INSTALL_FAILED;
    }

    /**
     * Whether something of this server's may be on its node: a guest, or what a failed install
     * left of one. False for a server whose first install never got to creating it.
     */
    public function mayHaveGuest(): bool
    {
        return match ($this->lifecycle) {
            // One without a deployment waits for its first operating system.
            ServerLifecycle::DEFERRED_OS_SELECTION => $this->hasStartedCreatingGuest(),
            // One without a deployment was installed by 5.x, which kept no record of how far it got.
            ServerLifecycle::INSTALLING,
            ServerLifecycle::INSTALL_FAILED => $this->hasStartedCreatingGuest() || $this->deployments()->doesntExist(),
            // Decided when the deletion was first asked for.
            ServerLifecycle::DELETING,
            ServerLifecycle::DELETION_FAILED => $this->deployments()
                ->where('type', DeploymentType::DELETE)
                ->latest('id')
                ->first()
                ?->steps()->where('name', 'delete-vm')->exists() ?? true,
            default => true,
        };
    }

    private function hasStartedCreatingGuest(): bool
    {
        // A UUID is recorded right before the first create is sent.
        return $this->smbios_uuid !== null
            || $this->deployments()
                ->where(fn (Builder $query) => $query
                    ->where('type', DeploymentType::IMPORT)
                    ->orWhereHas('steps', fn (Builder $steps) => $steps
                        ->where('name', '!=', 'fetch-image')
                        ->whereNotNull('started_at')))
                ->exists();
    }

    /**
     * `$current` with this server's UUID in it, minting the UUID if the server has none yet. Only
     * that field is replaced: an image can carry other smbios1 fields, such as a manufacturer,
     * that are its own business.
     */
    public function smbiosConfig(string $current): string
    {
        if ($this->smbios_uuid === null) {
            $this->forceFill(['smbios_uuid' => Str::lower(Str::uuid()->toString())])->save();
        }

        $fields = array_filter(
            explode(',', $current),
            fn (string $field) => $field !== '' && ! Str::startsWith($field, 'uuid='),
        );

        return implode(',', ["uuid={$this->smbios_uuid}", ...$fields]);
    }

    /** Whether the server's VM has this UUID, or had it before. */
    public function hasHadGuest(string $uuid): bool
    {
        return in_array(Str::lower($uuid), [Str::lower((string) $this->smbios_uuid), ...($this->former_smbios_uuids ?? [])], true);
    }

    /** Takes a UUID as one the server's VM had before. Doesn't save it. */
    public function rememberFormerGuest(string $uuid): void
    {
        $this->former_smbios_uuids = array_values(array_unique([...($this->former_smbios_uuids ?? []), Str::lower($uuid)]));
    }

    /** Whether one of the server's disks is being copied to another storage. */
    public function isMovingDisk(): bool
    {
        return $this->disks()->whereNotNull('moving_to_storage_id')->exists();
    }

    public function isInstalling(): bool
    {
        return $this->lifecycle->isInstalling();
    }

    /**
     * Whether the server is administratively suspended.
     *
     * Read off its own column rather than the lifecycle: suspension coexists with whatever
     * stage the server is in, so a suspended server can also be `installing` or `ready`.
     * Callers that want "usable right now" need both this and {@see isReady()}.
     */
    public function isSuspended(): bool
    {
        return $this->suspended_at !== null;
    }

    /**
     * Whether the server has finished provisioning with nothing in flight.
     *
     * Says nothing about suspension -- see {@see isSuspended()}.
     */
    public function isReady(): bool
    {
        return $this->lifecycle->isReady();
    }

    /** What this server's non-failed backups count toward its storage limit, in bytes. */
    public function nonFailedBackupSize(): int
    {
        return (int) $this->backups()->nonFailed()->sum(DB::raw(Backup::COUNTED_SIZE));
    }

    /**
     * Whether no server in the node's scope already holds this VMID.
     *
     * The scope is the cluster, not the node: PVE enforces vmid uniqueness
     * cluster-wide, and the placement reconciler looks servers up by
     * (cluster, vmid) after an HA move -- two rows sharing a vmid inside one
     * cluster would make that lookup ambiguous. A standalone or not-yet-
     * resolved node falls back to checking itself alone.
     */
    public static function isUniqueVmId(Node $node, int $vmid, ?self $except = null): bool
    {
        $query = static::query()
            ->where('vmid', $vmid)
            ->when($except?->getKey(), fn (Builder $q, int $id) => $q->whereKeyNot($id));

        if ($node->cluster_id !== null && ! $node->cluster->isStandalone()) {
            $query->whereHas('node', fn (Builder $q) => $q->where('cluster_id', $node->cluster_id));
        } else {
            $query->where('node_id', $node->id);
        }

        return ! $query->exists();
    }

    /**
     * Whether a given UUID and UUID-Short string are unique to a server.
     */
    public static function isUniqueUuidCombo(string $uuid, string $short): bool
    {
        return ! static::query()
            ->where('uuid', $uuid)
            ->orWhere('uuid_short', $short)
            ->exists();
    }
}
