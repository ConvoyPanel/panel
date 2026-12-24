<?php

namespace App\Support\Backups;

use App\Data\Server\Proxmox\Backup\BackupData;
use App\Models\Node;

/** Where a backup's archive is: a node that can read it, and what Proxmox says about it there. */
final readonly class BackupLocation
{
    public function __construct(
        public Node $node,
        public BackupData $archive,
    ) {}
}
