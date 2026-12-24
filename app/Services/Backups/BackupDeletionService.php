<?php

namespace App\Services\Backups;

use App\Exceptions\Service\Backup\BackupLockedException;
use App\Jobs\Backup\WaitUntilBackupIsDeletedJob;
use App\Models\Backup;

/**
 * Deletes a backup: the archive first, and the panel's record of it once the archive is gone.
 * A record deleted ahead of a refusal would leave a file nobody can see or delete.
 */
class BackupDeletionService
{
    public function __construct(private BackupArchiveService $archives) {}

    public function handle(Backup $backup): void
    {
        if ($backup->is_locked && is_null($backup->error_code) && ! is_null($backup->completed_at)) {
            throw new BackupLockedException;
        }

        // One that failed before Proxmox wrote anything has no archive.
        $location = $backup->file_name === null && $backup->error_code !== null
            ? null
            : $this->archives->locate($backup);

        $upid = $location === null ? null : $this->archives->delete($backup, $location);

        if ($upid !== null) {
            WaitUntilBackupIsDeletedJob::dispatch($backup, $upid, $location->node->id);

            return;
        }

        $backup->delete();
    }
}
