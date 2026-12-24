<?php

namespace App\Exceptions\Service\Backup;

use App\Exceptions\HasErrorCode;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Throwable;

/** The storage that holds a backup can't be read right now, so nobody can say whether it is there. */
class BackupStorageUnavailableException extends ConflictHttpException implements HasErrorCode
{
    public function __construct(string $storage, ?Throwable $previous = null)
    {
        parent::__construct(
            __("Convoy can't read the storage this backup is on (:storage). Try again when its node and the storage are online.", ['storage' => $storage]),
            $previous,
        );
    }

    public function errorCode(): string
    {
        return 'backup_storage_unavailable';
    }
}
