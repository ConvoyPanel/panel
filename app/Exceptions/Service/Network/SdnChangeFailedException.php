<?php

namespace App\Exceptions\Service\Network;

use App\Exceptions\HasErrorCode;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

class SdnChangeFailedException extends HttpException implements HasErrorCode
{
    public function __construct(string $reason, ?Throwable $previous = null)
    {
        parent::__construct(502, __("Proxmox didn't apply the SDN change: :reason", ['reason' => $reason]), $previous);
    }

    public function errorCode(): string
    {
        return 'sdn_change_failed';
    }
}
