<?php

namespace App\Data\Server\Migration;

use App\Data\Server\Proxmox\Migration\MigrationPreconditionData;
use App\Models\NetworkInterface;
use App\Models\Storage;
use Illuminate\Support\Collection;

/** The verdict on one way to move a server, with the storage and network it lands on. */
class MigrationDestination
{
    public function __construct(
        public readonly MigrationCandidateData $candidate,
        public readonly MigrationPreconditionData $preconditions,
        /** The storage picked for the disks. Null when they stay on shared ones, or when it still has to be picked. */
        public readonly ?Storage $storage = null,
        public readonly ?NetworkInterface $interface = null,
        /** @var array<string, string> the storages whose disks go to one of another name, by their names */
        public readonly array $storageMap = [],
        /** Why no storage is set although one has to be picked. */
        public readonly ?string $storageRefusal = null,
        /** @var Collection<int, MigrationStorageData> */
        public readonly Collection $storages = new Collection,
    ) {}
}
