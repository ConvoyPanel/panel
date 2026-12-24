<?php

namespace App\Exceptions\Service\Backup;

use App\Exceptions\HasCustomerMessage;
use App\Support\FailureReason;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/** Proxmox wouldn't protect a backup's archive, or lift its protection. */
class BackupProtectionRefusedException extends ConflictHttpException implements HasCustomerMessage
{
    public function __construct(string $reason)
    {
        parent::__construct(__("Proxmox didn't change the backup's protection: :reason", ['reason' => FailureReason::clean($reason)]));
    }

    public function customerMessage(): string
    {
        return __("The backup's lock wasn't changed because the node reported an error.");
    }

    public function errorCode(): string
    {
        return 'backup_protection_refused';
    }
}
