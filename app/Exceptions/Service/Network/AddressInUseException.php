<?php

namespace App\Exceptions\Service\Network;

use App\Exceptions\HasErrorCode;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class AddressInUseException extends ConflictHttpException implements HasErrorCode
{
    public function __construct(int $addressId)
    {
        parent::__construct(
            __('Address :address_id is currently in use by another server.', ['address_id' => $addressId]),
        );
    }

    public function errorCode(): string
    {
        return 'address_in_use';
    }
}
