<?php

namespace App\Services\Nodes;

use App\Models\Node;
use App\Models\Storage;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Whether a storage can take more disk. Every path that hands out disk space asks here, so a
 * create, a resize, an added disk and automatic placement are held to the same limits:
 *
 * - live free space, less the storage's reserve, which fails open when the node doesn't
 *   answer;
 * - when the storage has an `overallocate`, the disk the panel has handed out on it against
 *   its capacity. That is the limit that matters on thin storage, where a new disk takes
 *   almost nothing until it is written to and free space keeps looking ample.
 */
class StorageCapacityService
{
    public function __construct(private LiveStorageService $live) {}

    /** Why the storage can't take `$bytes` more, or null when it can. */
    public function rejects(Node $node, Storage $storage, int $bytes): ?string
    {
        if ($bytes <= 0) {
            return null;
        }

        $free = $this->live->freeForConvoy($node, $storage);

        if ($free !== null && $bytes > $free) {
            return __('The storage ":storage" does not have enough disk space available.', ['storage' => $storage->name]);
        }

        $limit = $this->provisioningLimit($node, $storage);

        if ($limit !== null && $this->provisioned($node, $storage) + $bytes > $limit) {
            return __('The storage ":storage" has handed out all the disk its overallocation allows.', ['storage' => $storage->name]);
        }

        return null;
    }

    /**
     * Bytes of disk the panel may hand out on the storage in all, or null for no limit:
     * capacity plus the overallocation. Null too when the capacity isn't known.
     */
    public function provisioningLimit(Node $node, Storage $storage): ?int
    {
        $overallocate = $storage->settingsOn($node)['overallocate'];

        if ($overallocate === null) {
            return null;
        }

        $capacity = $storage->recordedCapacity($node)['total']
            ?? $this->live->get($node, $storage->name)->total
            ?? ($storage->size > 0 ? (int) $storage->size : null);

        if ($capacity === null) {
            return null;
        }

        return (int) floor($capacity * (1 + $overallocate / 100));
    }

    /**
     * Disk handed out on the storage: its servers' disks and the backups kept on it. On a
     * local storage only this node's count, since each node has its own.
     */
    public function provisioned(Node $node, Storage $storage): int
    {
        return collect([$storage->serverDisks(), $storage->backups()])->sum(fn (HasMany $query): int => (int) $query
            ->when($storage->isLocal(), fn ($query) => $query
                ->whereHas('server', fn ($query) => $query->where('node_id', $node->id)))
            ->sum('size'));
    }
}
