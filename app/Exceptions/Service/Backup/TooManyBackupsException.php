<?php

namespace App\Exceptions\Service\Backup;

use App\Exceptions\HasErrorCode;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class TooManyBackupsException extends ConflictHttpException implements HasErrorCode
{
    public function __construct(int $backupLimit)
    {
        parent::__construct(trans_choice(
            'Cannot create a new backup, this server has reached its limit of :count backup.|Cannot create a new backup, this server has reached its limit of :count backups.',
            $backupLimit,
        ));
    }

    public function errorCode(): string
    {
        return 'too_many_backups';
    }
}
