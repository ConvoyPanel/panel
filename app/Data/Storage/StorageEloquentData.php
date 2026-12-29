<?php

namespace App\Data\Storage;

use App\Models\Node;
use App\Models\Storage;
use App\Support\StorageBackends;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Spatie\LaravelData\Attributes\MapInputName;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Mappers\SnakeCaseMapper;

use function max;

#[MapInputName(SnakeCaseMapper::class)]
class StorageEloquentData extends Data
{
    public function __construct(
        public int $id,
        public ?string $displayName,
        public ?string $description,
        public string $name,
        public int $size,
        public ?int $reservedBytes,
        /** Percent over capacity the disk handed out may reach; null is no limit. */
        public ?int $overallocate,
        /** Whether automatic placement may pick it. */
        public bool $isPlacementTarget,
        public bool $storesKvm,
        public bool $storesLxc,
        public bool $storesLxcTemplates,
        public bool $storesBackups,
        public bool $storesIso,
        public bool $storesSnippets,
        public bool $storesImport,
        public ?int $backupOrder,
        /**
         * The other nodes reaching this same storage, named.
         *
         * A shared pool's capacity is not this node's alone, and a badge saying
         * "shared" does not convey that -- an operator reading 20 TiB of free
         * Ceph on four nodes will happily plan four nodes' growth against one
         * disk. Naming the others is what stops that.
         *
         * @var array<int, array{id: int, name: string}>
         */
        public array $sharedWith,
        /**
         * The nodes whose Proxmox can't read it, the one it is viewed from included.
         *
         * @var array<int, array{id: int, name: string}>
         */
        public array $offlineOn,
        /**
         * Nodes outside its cluster that keep backups in the same namespace of a backup server.
         *
         * @var array<int, string>
         */
        public array $sameDatastoreOn,
        /** Which backups Proxmox keeps on it by a rule of its own, such as `keep-last=3`. */
        public ?string $retention,
        // What Proxmox says this storage is, recorded by the poll. Null until a
        // node has reported it at least once.
        public ?string $pveType,
        public ?bool $isPveShared,
        public ?string $pveContent,
        /**
         * Whether what is allocated may exceed physical usage — thin
         * backends and PBS. The UI needs this to know that a large gap is
         * ordinary rather than something to warn about.
         */
        public bool $isThin,
        // Convoy's own bookkeeping (bytes) — what it has allocated, per resource.
        public int $serverUsage,
        public int $backupUsage,
        public int $isoUsage,
        // Sum of the three above — "Allocated by Convoy".
        public int $allocatedByConvoy,
        // Whether Proxmox can read it, on the node it is viewed from or on any of them, and the
        // figures below are from one of the last polls.
        public bool $online,
        /**
         * Where the physical figures came from: `recorded` by a poll, or
         * `unknown` if no node has ever reported it. Never asked for here: a
         * storage that hangs would hold the page, and a worker on the node.
         */
        public string $capacitySource,
        /** When the physical figures were observed. Null when never. */
        public ?CarbonImmutable $observedAt,
        public ?int $physicalTotal,
        public ?int $physicalUsed,
        public ?int $physicalFree,
        /**
         * physicalUsed − allocatedByConvoy: the slice Convoy cannot account for.
         *
         * Null when there is nothing to subtract from, and null on thin or
         * deduplicating backends where the subtraction is not valid — there the
         * ledger legitimately exceeds physical bytes, and clamping the result at
         * zero would present "no unaccounted space" as a finding rather than an
         * artifact of the arithmetic.
         */
        public ?int $untracked,
        // What a new disk may actually consume: physicalFree − reservedBytes.
        public ?int $freeForConvoy,
    ) {}

    public static function fromModel(
        Storage $storage,
        ?Node $viewedFrom = null,
    ): self {
        $serverUsage = (int) ($storage->server_usage ?? 0);
        $backupUsage = (int) ($storage->backup_usage ?? 0);
        $isoUsage = (int) ($storage->iso_usage ?? 0);
        $allocated = $serverUsage + $backupUsage + $isoUsage;
        $settings = $storage->settingsOn($viewedFrom);
        $reserved = (int) $settings['reserved_bytes'];
        $isThin = StorageBackends::isThin($storage->pve_type);

        // Whatever the poll last wrote -- the viewing node's own reading when
        // one is in scope, and the definition's resolved figure (freshest for
        // shared, summed for local) when not.
        // `free` is derived rather than stored: PVE gives used and total on the
        // cluster rows, and total − used is the same number it would have
        // reported.
        $recorded = $storage->recordedCapacity($viewedFrom);

        ['at' => $observedAt, 'total' => $total, 'used' => $used] = $recorded;
        $physicalFree = $total !== null ? max(0, $total - $used) : null;

        $nodes = $viewedFrom !== null || $storage->relationLoaded('nodes') ? $storage->nodes : new Collection;
        $offlineOn = $nodes->filter(fn (Node $node): bool => $node->pivot->offline_since !== null);
        $isOffline = $viewedFrom !== null
            ? $offlineOn->contains($viewedFrom)
            : $offlineOn->isNotEmpty() && $offlineOn->count() === $nodes->count();

        return new self(
            id: $storage->id,
            displayName: $storage->display_name,
            description: $storage->description,
            name: $storage->name,
            size: (int) $storage->size,
            reservedBytes: $settings['reserved_bytes'],
            overallocate: $settings['overallocate'],
            isPlacementTarget: $settings['is_placement_target'],
            storesKvm: (bool) $storage->stores_kvm,
            storesLxc: (bool) $storage->stores_lxc,
            storesLxcTemplates: (bool) $storage->stores_lxc_templates,
            storesBackups: (bool) $storage->stores_backups,
            storesIso: (bool) $storage->stores_iso,
            storesSnippets: (bool) $storage->stores_snippets,
            storesImport: (bool) $storage->stores_import,
            backupOrder: $storage->pivot?->backup_order,
            sharedWith: $nodes
                ->reject(fn (Node $node): bool => $viewedFrom !== null && $node->is($viewedFrom))
                // Carries the id as well as the name so a list with no node
                // in scope can link to each one -- a fleet page you cannot
                // navigate from is a dead end.
                ->map(fn (Node $node): array => [
                    'id' => $node->id,
                    'name' => $node->display_name ?? $node->name,
                ])
                ->values()
                ->all(),
            offlineOn: $offlineOn
                ->map(fn (Node $node): array => ['id' => $node->id, 'name' => $node->display_name ?? $node->name])
                ->values()
                ->all(),
            sameDatastoreOn: $storage->pve_type !== 'pbs' || $storage->remote_target === null
                ? []
                : $storage->nodesOnSameTarget()->pluck('display_name')->all(),
            retention: $storage->pve_retention,
            pveType: $storage->pve_type,
            isPveShared: $storage->is_pve_shared,
            pveContent: $storage->pve_content,
            isThin: $isThin,
            serverUsage: $serverUsage,
            backupUsage: $backupUsage,
            isoUsage: $isoUsage,
            allocatedByConvoy: $allocated,
            online: ! $isOffline && Storage::isCurrent($observedAt),
            capacitySource: $observedAt === null ? 'unknown' : 'recorded',
            observedAt: $observedAt,
            physicalTotal: $total,
            physicalUsed: $used,
            physicalFree: $physicalFree,
            untracked: $used !== null && ! $isThin ? max(0, $used - $allocated) : null,
            freeForConvoy: $physicalFree !== null
                ? max(0, $physicalFree - $reserved)
                : null,
        );
    }
}
