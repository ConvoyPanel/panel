<?php

namespace App\Exceptions\Service\Address;

use App\Exceptions\HasErrorCode;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class AddressReservedBySystemException extends ConflictHttpException implements HasErrorCode
{
    public function __construct()
    {
        parent::__construct(__("This is the block's network, gateway or broadcast address, which stays reserved."));
    }

    public function errorCode(): string
    {
        return 'address_reserved_by_system';
    }
}
