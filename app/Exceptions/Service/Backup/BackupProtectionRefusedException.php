<?php

namespace App\Exceptions\Service\Backup;

use App\Exceptions\HasErrorCode;
use App\Support\FailureReason;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/** Proxmox wouldn't protect a backup's archive, or lift its protection. */
class BackupProtectionRefusedException extends ConflictHttpException implements HasErrorCode
{
    public function __construct(string $reason)
    {
        parent::__construct(__("Proxmox didn't change the backup's protection: :reason", ['reason' => FailureReason::clean($reason)]));
    }

    public function errorCode(): string
    {
        return 'backup_protection_refused';
    }
}
