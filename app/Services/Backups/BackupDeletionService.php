<?php

namespace App\Services\Backups;

use App\Exceptions\Service\Backup\BackupInProgressException;
use App\Exceptions\Service\Backup\BackupLockedException;
use App\Jobs\Backup\WaitUntilBackupIsDeletedJob;
use App\Models\Backup;
use App\Support\Backups\BackupDeletionProgress;
use App\Support\Backups\BackupThrottle;

/**
 * Deletes a backup: the archive first, and the panel's record of it once the archive is gone.
 * A record deleted ahead of a refusal would leave a file nobody can see or delete.
 */
class BackupDeletionService
{
    public function __construct(private BackupArchiveService $archives) {}

    /** @return bool whether it is gone, or false while Proxmox is still deleting the archive */
    public function handle(Backup $backup): bool
    {
        if ($backup->completed_at === null) {
            throw new BackupInProgressException;
        }

        if ($backup->is_locked && $backup->error_code === null) {
            throw new BackupLockedException;
        }

        // One that failed before Proxmox wrote anything has no archive.
        $location = $backup->file_name === null && $backup->error_code !== null
            ? null
            : $this->archives->locateToDelete($backup);

        $upid = $location === null ? null : $this->archives->delete($backup, $location);

        if ($upid !== null) {
            BackupDeletionProgress::start($backup);
            WaitUntilBackupIsDeletedJob::dispatch($backup, $upid, $location->node->id);

            return false;
        }

        BackupThrottle::remember($backup);
        $backup->delete();

        return true;
    }
}
