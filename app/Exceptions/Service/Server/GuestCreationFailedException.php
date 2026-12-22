<?php

namespace App\Exceptions\Service\Server;

use RuntimeException;

class GuestCreationFailedException extends RuntimeException
{
    public function __construct(string $reason)
    {
        parent::__construct("Proxmox couldn't create the VM: {$reason}");
    }
}
