<?php

namespace App\Data\Server\Import;

use Spatie\LaravelData\Data;

/** A real disk on the guest: not a CD-ROM, not the cloud-init drive. */
class ImportDiskData extends Data
{
    public function __construct(
        /** The config key, `scsi0`. */
        public readonly string $interface,
        /** Convoy's storage row, or null when that storage isn't discovered on the node. */
        public readonly ?int $storageId,
        /** The storage as Proxmox names it. */
        public readonly string $storageName,
        /** Bytes. */
        public readonly int $size,
        public readonly bool $isBoot,
    ) {}
}
