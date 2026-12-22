<?php

namespace App\Exceptions\Service\Server\Allocation;

use App\Exceptions\HasErrorCode;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

/**
 * Proxmox accepted a change to a server's disks and then its task failed.
 */
class DiskUpdateFailedException extends ServiceUnavailableHttpException implements HasErrorCode
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct(null, __("Proxmox couldn't change the disks: :reason", ['reason' => $reason]));
    }

    public function errorCode(): string
    {
        return 'disk_update_failed';
    }
}
