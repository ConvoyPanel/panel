<?php

namespace App\Exceptions\Service\Server\Allocation;

use App\Exceptions\HasErrorCode;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

class ISOAlreadyUnmountedException extends BadRequestHttpException implements HasErrorCode
{
    public function __construct()
    {
        parent::__construct(__("This ISO isn't mounted."));
    }

    public function errorCode(): string
    {
        return 'iso_already_unmounted';
    }
}
