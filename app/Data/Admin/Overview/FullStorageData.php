<?php

namespace App\Data\Admin\Overview;

use Spatie\LaravelData\Data;

/** A storage that is nearly full where Proxmox last read it. */
class FullStorageData extends Data
{
    public function __construct(
        public int $id,
        public string $name,
        /** The node whose disk it is. Null for a shared storage, which is full on all of its nodes. */
        public ?string $node,
        public int $used,
        public int $total,
        public float $percent,
        /** Server disks and backups there, at the sizes they were given. */
        public int $allocated,
    ) {}
}
