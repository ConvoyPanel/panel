<?php

namespace App\Services\Nodes;

use App\Models\Node;
use App\Models\Storage;

/**
 * Whether a storage can take more disk. Every path that hands out disk space asks here, so a
 * create, a resize and an added disk are held to the same limits.
 */
class StorageCapacityService
{
    public function __construct(private LiveStorageService $live) {}

    /**
     * Why the storage can't take `$bytes` more, or null when it can.
     *
     * Live free space fails open when the node doesn't answer: a check that can't be made
     * shouldn't block the operator.
     */
    public function rejects(Node $node, Storage $storage, int $bytes): ?string
    {
        if ($bytes <= 0) {
            return null;
        }

        $free = $this->live->freeForConvoy($node, $storage);

        if ($free !== null && $bytes > $free) {
            return "The storage \"{$storage->name}\" does not have enough disk space available.";
        }

        return null;
    }
}
