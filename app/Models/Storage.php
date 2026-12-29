<?php

namespace App\Models;

use App\Enums\Node\Storage\StorageContentType;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * One `storage.cfg` definition, scoped to its cluster (or to a standalone
 * node's singleton scope) and unique by name within it. Which nodes actually
 * mount it -- and how full each mount is -- lives on the `storage_to_node`
 * links, so one shared pool is one row with N links, and one local definition
 * instantiated on N nodes is *also* one row with N links, each link carrying
 * that node's own figures.
 *
 * @property int $id
 * @property ?int $cluster_id
 * @property ?string $display_name
 * @property ?string $description
 * @property string $name
 * @property int $size
 * @property ?int $reserved_bytes
 * @property ?string $pve_type
 * @property ?bool $is_pve_shared
 * @property ?string $pve_content
 * @property bool $stores_kvm
 * @property bool $stores_lxc
 * @property bool $stores_lxc_templates
 * @property bool $stores_backups
 * @property bool $stores_iso
 * @property bool $stores_import
 * @property bool $stores_snippets
 * @property int $server_usage
 * @property ?int $overallocate Percent over capacity the disk handed out may reach; null is no limit.
 * @property bool $is_placement_target Whether automatic placement may pick it.
 * @property int $backup_usage
 * @property int $iso_usage
 * @property ?StorageToNode $pivot
 * @property ?Cluster $cluster
 */
class Storage extends Model
{
    use HasFactory;

    public $timestamps = false;

    /** The column default, so a storage made in this request reads it before a refresh. */
    protected $attributes = [
        'is_placement_target' => true,
    ];

    protected $guarded = [
        'id',
    ];

    public static array $validationRules = [
        'display_name' => 'nullable|string|max:40',
        'description' => 'nullable|string|max:191',
        'name' => 'required|string|max:191',
        'size' => 'required|numeric|min:1',
        'reserved_bytes' => 'nullable|numeric|min:0',
        'overallocate' => 'nullable|integer|min:0|max:10000',
        'is_placement_target' => 'sometimes|boolean',
        // No `stores_*` rules: the content flags are never submitted. They are
        // read off Proxmox at registration and restated by every poll, so
        // accepting a client's version of them would only let it disagree with
        // the host.
    ];

    protected function casts(): array
    {
        return [
            'size' => 'integer',
            'reserved_bytes' => 'integer',
            'is_pve_shared' => 'boolean',
            'overallocate' => 'integer',
            'is_placement_target' => 'boolean',
        ];
    }

    /**
     * @return BelongsToMany<Node, $this, StorageToNode>
     */
    public function nodes(): BelongsToMany
    {
        return $this->belongsToMany(
            Node::class,
            'storage_to_node',
            'storage_id',
            'node_id',
        )
            ->using(StorageToNode::class)
            ->withPivot(StorageToNode::PIVOT_COLUMNS);
    }

    /**
     * The nodes outside this storage's cluster that keep backups in the same place on the same
     * backup server. They need a namespace each: a backup there goes by its VMID and time alone.
     *
     * @return Builder<Node>
     */
    public function nodesOnSameTarget(): Builder
    {
        return Node::query()
            ->whereHas('storages', fn (Builder $storages) => $storages
                ->where('pve_type', 'pbs')
                ->whereNotNull('remote_target')
                ->where('remote_target', $this->remote_target)
                ->whereKeyNot($this->id))
            ->orderBy('display_name');
    }

    /**
     * @return BelongsTo<Cluster, $this>
     */
    public function cluster(): BelongsTo
    {
        return $this->belongsTo(Cluster::class);
    }

    /**
     * The last observed capacity, resolved per placement.
     *
     * The figures live on the (storage, node) links, so "how full is it" needs
     * a node in scope. Given one, the answer is that link's own reading. Fleet
     * wide it depends on the backend: a shared pool is one pool however many
     * nodes read it, so the freshest reading stands for all of them; a local
     * definition names a different disk on every node, so the readings sum --
     * and the sum is only as fresh as its stalest part, which is why `at`
     * takes the oldest timestamp there.
     *
     * @return array{total: ?int, used: ?int, at: ?CarbonImmutable}
     */
    public function recordedCapacity(?Node $node = null): array
    {
        $observed = $this->observedLinks()
            ->filter(fn (StorageToNode $link): bool => $link->discovered_at !== null);

        if ($node !== null) {
            $observed = $observed->where('node_id', $node->id);
        }

        if ($observed->isEmpty()) {
            return ['total' => null, 'used' => null, 'at' => null];
        }

        if ($node !== null || $this->is_pve_shared) {
            /** @var StorageToNode $freshest */
            $freshest = $observed->sortByDesc('discovered_at')->first();

            return [
                'total' => (int) $freshest->discovered_total,
                'used' => (int) $freshest->discovered_used,
                'at' => $freshest->discovered_at,
            ];
        }

        return [
            'total' => (int) $observed->sum('discovered_total'),
            'used' => (int) $observed->sum('discovered_used'),
            'at' => $observed->min('discovered_at'),
        ];
    }

    /** Whether a reading is from one of the last polls, and so still says how full the storage is. */
    public static function isCurrent(?CarbonImmutable $observedAt): bool
    {
        return $observedAt !== null && $observedAt->gt(now()->subMinutes(Node::STATUS_TTL_MINUTES));
    }

    /**
     * Whether the node could use the storage at the last poll. Proxmox leaves a storage that is
     * turned off out of its list, so one that wasn't read while the node was is off.
     */
    public function isUsableOn(Node $node): bool
    {
        /** @var ?StorageToNode $link */
        $link = $this->observedLinks()->firstWhere('node_id', $node->id);

        return $link?->offline_since === null
            && ($link?->discovered_at === null
                || self::isCurrent($link->discovered_at)
                || ! self::isCurrent($node->last_seen_at?->toImmutable()));
    }

    /** Whether the storage had that much room at the last poll, or nobody can say. */
    public function hasRecordedRoom(Node $node, int $bytes): bool
    {
        $recorded = $this->recordedCapacity($node);

        return ! self::isCurrent($recorded['at'])
            || $bytes < $recorded['total'] - $recorded['used'] - (int) $this->settingsOn($node)['reserved_bytes'];
    }

    /**
     * The limits and placement setting that apply to this storage on a node:
     * the node's own when it has them, the storage's otherwise.
     *
     * @return array{reserved_bytes: ?int, overallocate: ?int, is_placement_target: bool}
     */
    public function settingsOn(?Node $node): array
    {
        /** @var ?StorageToNode $link */
        $link = $node === null ? null : $this->observedLinks()->firstWhere('node_id', $node->id);
        $source = $link?->has_own_settings && ! $this->is_pve_shared ? $link : $this;

        return [
            'reserved_bytes' => $source->reserved_bytes,
            'overallocate' => $source->overallocate,
            'is_placement_target' => $source->is_placement_target ?? true,
        ];
    }

    /**
     * Give a node its own limits for this storage, or drop them again when
     * they are the storage's.
     *
     * @param  array{reserved_bytes?: ?int, overallocate?: ?int, is_placement_target?: bool}  $settings
     * @return list<string> the ones that changed
     */
    public function setSettingsOn(Node $node, array $settings): array
    {
        $before = $this->settingsOn($node);
        $settings = [...$before, ...Arr::only($settings, StorageToNode::SETTINGS)];
        $isOwn = $settings !== $this->settingsOn(null);

        StorageToNode::query()
            ->where('storage_id', $this->id)
            ->where('node_id', $node->id)
            ->update(['has_own_settings' => $isOwn, ...$settings]);

        $this->unsetRelation('nodes');

        return array_keys(array_filter($settings, fn ($value, $key): bool => $value != $before[$key], ARRAY_FILTER_USE_BOTH));
    }

    /**
     * Whether Proxmox says this is a different disk on every node. False until
     * a poll has said either way.
     */
    public function isLocal(): bool
    {
        return $this->is_pve_shared === false;
    }

    /**
     * This storage's links, from the loaded relation when the caller eager
     * loaded it (one query for a whole listing) and from a query when not.
     *
     * @return Collection<int, StorageToNode>
     */
    private function observedLinks(): Collection
    {
        if ($this->relationLoaded('nodes')) {
            return $this->nodes->map(fn (Node $node) => $node->pivot)->values();
        }

        return StorageToNode::query()->where('storage_id', $this->id)->get()->toBase();
    }

    /**
     * Get the servers whose primary disk resides on this storage.
     */
    public function servers(): HasMany
    {
        return $this->hasMany(Server::class);
    }

    /**
     * Get the VM disks (primary and secondary) that reside on this storage.
     * This is the disk-oriented source for "Allocated by Convoy" — a server
     * can have disks on several storages, so we sum disk rows, not servers.
     */
    public function serverDisks(): HasMany
    {
        return $this->hasMany(ServerDisk::class);
    }

    /**
     * Get the backups stored on this storage.
     */
    public function backups(): HasMany
    {
        // Assumes 'storage_id' foreign key exists on the 'backups' table
        return $this->hasMany(Backup::class);
    }

    /**
     * Query Scope to automatically include the sums of related storage usage.
     *
     * Call this like: Storage::withUsageSums()->find(1);
     *
     * Given a node, a local storage counts only that node's servers: the other
     * nodes' disks are on their own copy of it. A shared one always counts all.
     *
     * @param  Builder  $query  The Eloquent query builder.
     */
    public function scopeWithUsageSums(Builder $query, ?Node $node = null): void
    {
        $onNode = fn (string $table): Closure => fn (Builder $related) => $related->when($node, fn (Builder $related) => $related->whereRaw(
            "(storages.is_pve_shared is distinct from false or {$table}.server_id in (select id from servers where node_id = ?))",
            [$node->id],
        ));

        $query->withSum(['serverDisks as servers_sum_disk' => $onNode('server_disks')], 'size')
            ->withSum(['backups as backups_sum_size' => $onNode('backups')], DB::raw(Backup::COUNTED_SIZE));
    }

    /**
     * Helper method to get usage value, checking for pre-loaded sums first.
     *
     * @param  string  $relationshipName  The name of the relationship method (e.g., 'servers').
     * @param  string|Expression  $sumColumn  The column to sum on the related table (e.g., 'disk').
     * @param  string  $preloadedSumAttribute  The expected attribute name if loaded via withSum (e.g., 'servers_sum_disk').
     */
    private function getUsageAttributeValue(string $relationshipName, string|Expression $sumColumn, string $preloadedSumAttribute): int
    {
        if (array_key_exists($preloadedSumAttribute, $this->attributes)) {
            // Return the preloaded value, defaulting to 0 if null
            return (int) ($this->attributes[$preloadedSumAttribute] ?? 0);
        }

        // Fallback: Calculate on the fly using the relationship method
        // Warning: Can cause N+1 query issues if withSum wasn't used on collections
        // Use Str::camel to call the relationship method dynamically (e.g., 'servers' -> $this->servers())
        $relationshipMethod = Str::camel($relationshipName);
        if (method_exists($this, $relationshipMethod)) {
            return (int) ($this->$relationshipMethod()->sum($sumColumn) ?? 0);
        }

        // Return 0 if the relationship method doesn't exist (should not happen with the correct usage)
        return 0;
    }

    /**
     * Accessor for server disk usage.
     */
    public function getServerUsageAttribute(): int
    {
        return $this->getUsageAttributeValue('serverDisks', 'size', 'servers_sum_disk');
    }

    /**
     * Accessor for backup size usage.
     */
    public function getBackupUsageAttribute(): int
    {
        return $this->getUsageAttributeValue('backups', DB::raw(Backup::COUNTED_SIZE), 'backups_sum_size');
    }

    /**
     * Accessor for ISO size usage.
     */
    /**
     * Always zero, and deliberately so.
     *
     * ISOs are no longer placed on a storage by the panel: a node fetches one
     * when someone mounts it, and the copy is a cache PVE owns. The panel has
     * no record of which storages hold which ISOs, and inventing one would mean
     * reporting an allocation nobody made. The real figure is the storage's own
     * `used`, which PVE reports and which already includes them.
     */
    public function getIsoUsageAttribute(): int
    {
        return 0;
    }

    /**
     * Whether PVE says this storage accepts a kind of content.
     *
     * Read off `pve_content` rather than a column per type, because the list is
     * Proxmox's answer and it was already stored: keeping seven booleans beside
     * it meant one fact written twice, and every new content type cost a
     * migration plus five edits that could disagree with each other.
     *
     * A null list means "PVE has not told us yet", which is not the same as
     * "holds nothing" -- but it still answers false, because a storage the
     * panel cannot confirm is not one it should place anything on.
     */
    public function stores(StorageContentType $type): bool
    {
        return StorageContentType::flagsFor($this->pve_content)[$type->toModelAttributeName()] ?? false;
    }

    /** A Proxmox Backup Server compresses what it stores in its own way, whatever is asked for. */
    public function compressesBackups(): bool
    {
        return $this->pve_type !== 'pbs';
    }

    /**
     * The same question, asked of the database.
     *
     * Matched against a delimited list rather than as a substring, so `iso`
     * cannot be answered by a storage that only holds `vztmpl` -- the same trap
     * {@see StorageContentType::flagsFor} exists to avoid in PHP.
     */
    public function scopeStores(Builder $query, StorageContentType $type): void
    {
        $query->whereRaw(
            "concat(',', coalesce(storages.pve_content, ''), ',') like ?",
            ['%,'.$type->toProxmoxString().',%'],
        );
    }

    public function getStoresKvmAttribute(): bool
    {
        return $this->stores(StorageContentType::KVM);
    }

    public function getStoresLxcAttribute(): bool
    {
        return $this->stores(StorageContentType::LXC);
    }

    public function getStoresLxcTemplatesAttribute(): bool
    {
        return $this->stores(StorageContentType::LXC_TEMPLATES);
    }

    public function getStoresBackupsAttribute(): bool
    {
        return $this->stores(StorageContentType::BACKUPS);
    }

    public function getStoresIsoAttribute(): bool
    {
        return $this->stores(StorageContentType::ISO);
    }

    public function getStoresImportAttribute(): bool
    {
        return $this->stores(StorageContentType::IMPORT);
    }

    public function getStoresSnippetsAttribute(): bool
    {
        return $this->stores(StorageContentType::SNIPPETS);
    }

    public function getRouteKeyName(): string
    {
        return 'id';
    }
}
