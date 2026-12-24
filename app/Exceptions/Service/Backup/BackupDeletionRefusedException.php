<?php

namespace App\Exceptions\Service\Backup;

use App\Exceptions\HasCustomerMessage;
use App\Support\FailureReason;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/** Proxmox took the request to delete an archive, and its task then failed. The archive is still there. */
class BackupDeletionRefusedException extends ConflictHttpException implements HasCustomerMessage
{
    public function __construct(string $reason)
    {
        parent::__construct(__("Proxmox didn't delete the backup: :reason", ['reason' => FailureReason::clean($reason)]));
    }

    public function customerMessage(): string
    {
        return __("The backup wasn't deleted because the node reported an error.");
    }

    public function errorCode(): string
    {
        return 'backup_deletion_refused';
    }
}
