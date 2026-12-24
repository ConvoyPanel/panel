<?php

namespace App\Jobs\Backup;

use App\Exceptions\Proxmox\RequestException;
use App\Exceptions\Service\Backup\BackupStorageUnavailableException;
use App\Models\Backup;
use App\Services\Backups\BackupArchiveService;
use Illuminate\Bus\Batchable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Queue\Attributes\WithoutRelations;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\SkipIfBatchCancelled;
use Illuminate\Queue\SerializesModels;

class DeleteBackupJob implements ShouldQueue
{
    use Batchable, Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Nothing is left to delete for a backup a retry of this has already dropped. */
    public bool $deleteWhenMissingModels = true;

    public int $tries = 3;

    public int $timeout = 60;

    public function __construct(
        #[WithoutRelations]
        public Backup $backup
    ) {}

    public function middleware(): array
    {
        return [new SkipIfBatchCancelled];
    }

    /**
     * @throws RequestException
     * @throws ConnectionException
     * @throws BackupStorageUnavailableException
     */
    public function handle(BackupArchiveService $archives): void
    {
        $location = $archives->locateToDelete($this->backup);

        // Deleted outside Convoy, or on a storage that no longer exists.
        if ($location === null) {
            $this->backup->delete();

            return;
        }

        $upid = $archives->startDeletion($this->backup, $location);

        $this->batch()->add(new WaitUntilBackupIsDeletedJob($this->backup, $upid, $location->node->id));
    }
}
