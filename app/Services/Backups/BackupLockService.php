<?php

namespace App\Services\Backups;

use App\Exceptions\Proxmox\RequestException;
use App\Exceptions\Service\Backup\BackupProtectionRefusedException;
use App\Exceptions\Service\Backup\BackupStorageUnavailableException;
use App\Models\Backup;
use Illuminate\Http\Client\ConnectionException;

/**
 * Locks a backup against deletion, or unlocks it: in the panel, and in Proxmox, where a retention
 * rule would otherwise delete it all the same.
 */
class BackupLockService
{
    public function __construct(private BackupArchiveService $archives) {}

    /**
     * @return bool whether anything changed
     *
     * @throws BackupStorageUnavailableException
     * @throws BackupProtectionRefusedException
     */
    public function handle(Backup $backup, bool $isLocked): bool
    {
        if ((bool) $backup->is_locked === $isLocked) {
            return false;
        }

        // One that still runs is protected when it finishes.
        $location = $backup->completed_at === null || $backup->error_code !== null
            ? null
            : $this->archives->locate($backup);

        if ($location !== null) {
            try {
                $this->archives->setProtected($location, $isLocked);
            } catch (RequestException $e) {
                throw new BackupProtectionRefusedException($e->getMessage());
            } catch (ConnectionException $e) {
                throw new BackupStorageUnavailableException($location->archive->storage(), $e);
            }
        }

        return $backup->update(['is_locked' => $isLocked]);
    }
}
