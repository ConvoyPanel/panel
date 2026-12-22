<?php

namespace App\Exceptions\Service\Backup;

use App\Exceptions\HasErrorCode;
use Illuminate\Support\Number;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

class BackupStorageFullException extends BadRequestHttpException implements HasErrorCode
{
    public function __construct(int $sizeLimit)
    {
        parent::__construct($sizeLimit === 0
            ? __('Cannot create a new backup, this server has no backup storage allowance.')
            : __('Cannot create a new backup, this server has used its :size of backup storage.', ['size' => Number::fileSize($sizeLimit)]));
    }

    public function errorCode(): string
    {
        return 'backup_storage_full';
    }
}
