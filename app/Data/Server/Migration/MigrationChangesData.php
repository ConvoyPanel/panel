<?php

namespace App\Data\Server\Migration;

use Spatie\LaravelData\Data;

/** What is different for the server after a move. */
class MigrationChangesData extends Data
{
    public function __construct(
        /** @var list<StorageChangeData> */
        public readonly array $storages,
        /** @var list<AddressChangeData> */
        public readonly array $addresses,
        /** @var list<PortChangeData> */
        public readonly array $ports,
        public readonly int $portForwardCount,
        /** How many can be restored where the server is now. */
        public readonly int $backupCount,
        /** How many of those the new node can't read, and so can't restore. */
        public readonly int $strandedBackupCount,
    ) {}
}
