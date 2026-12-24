<?php

namespace App\Exceptions\Service\Backup;

use App\Exceptions\HasErrorCode;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/** The backup is encrypted, and the server's node doesn't have the key it was encrypted with. */
class BackupKeyMissingException extends ConflictHttpException implements HasErrorCode
{
    public function __construct()
    {
        parent::__construct(__("This backup is encrypted and the server's node doesn't have its key, so it can't be restored. An administrator can add the key to the storage in Proxmox."));
    }

    public function errorCode(): string
    {
        return 'backup_key_missing';
    }
}
