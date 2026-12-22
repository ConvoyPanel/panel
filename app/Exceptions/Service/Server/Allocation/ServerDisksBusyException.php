<?php

namespace App\Exceptions\Service\Server\Allocation;

use App\Exceptions\HasErrorCode;
use App\Models\Server;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * A disk change asked for while something else is working on the server's disks. Proxmox
 * locks the guest for as long as a move or a build runs and would refuse the change.
 */
class ServerDisksBusyException extends ConflictHttpException implements HasErrorCode
{
    public static function throwIfBusy(Server $server): void
    {
        $reason = match (true) {
            $server->isMovingDisk() => __("Wait for the disk to finish moving before you change this server's disks."),
            $server->lifecycle->isBusy() => __("Wait for the operation in progress to finish before you change this server's disks."),
            default => null,
        };

        if ($reason !== null) {
            throw new self($reason);
        }
    }

    public function errorCode(): string
    {
        return 'server_disks_busy';
    }
}
