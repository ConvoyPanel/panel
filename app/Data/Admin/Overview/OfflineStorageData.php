<?php

namespace App\Data\Admin\Overview;

use Spatie\LaravelData\Data;

/** A storage Convoy uses that Proxmox can't read on at least one node. */
class OfflineStorageData extends Data
{
    public function __construct(
        public int $id,
        public string $name,
        /** @var array<int, string> the nodes that can't read it */
        public array $nodes,
        /** Servers on those nodes with a disk on it. */
        public int $servers,
    ) {}
}
