<?php

namespace App\Data\Storage;

use Spatie\LaravelData\Data;
use Spatie\LaravelData\DataCollection;

/**
 * Everything occupying a storage, grouped by what it is.
 */
class StorageConsumersData extends Data
{
    public function __construct(
        /** @var DataCollection<int, StorageConsumerData> */
        public DataCollection $servers,
        /** @var DataCollection<int, StorageConsumerData> */
        public DataCollection $backups,
        /** How many of them can be restored, and are lost to Convoy with the storage. */
        public int $restorableBackups,
        /** How many servers those are of. */
        public int $restorableBackupServers,
    ) {}
}
