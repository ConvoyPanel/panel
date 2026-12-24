<?php

namespace App\Exceptions\Service\Backup;

use App\Exceptions\HasErrorCode;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/** Proxmox is still writing the backup. Deleting its record now would leave the archive behind. */
class BackupInProgressException extends ConflictHttpException implements HasErrorCode
{
    public function __construct()
    {
        parent::__construct(__('This backup is still running. Delete it when it has finished.'));
    }

    public function errorCode(): string
    {
        return 'backup_in_progress';
    }
}
