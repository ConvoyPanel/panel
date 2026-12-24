<?php

namespace App\Exceptions\Service\Server\Allocation;

use App\Exceptions\HasErrorCode;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

class CannotShrinkDiskException extends UnprocessableEntityHttpException implements HasErrorCode
{
    public function __construct()
    {
        parent::__construct(__('A disk can only be grown, not shrunk.'));
    }

    public function errorCode(): string
    {
        return 'cannot_shrink_disk';
    }
}
