<?php

namespace App\Exceptions\Service\Server\Allocation;

use App\Exceptions\HasErrorCode;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class NoUniqueVmidException extends ConflictHttpException implements HasErrorCode
{
    public function __construct(?string $message = null)
    {
        parent::__construct($message ?? __('There is no available VMID to use.'));
    }

    public function errorCode(): string
    {
        return 'no_unique_vmid';
    }
}
