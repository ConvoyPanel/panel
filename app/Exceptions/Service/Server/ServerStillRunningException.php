<?php

namespace App\Exceptions\Service\Server;

use App\Services\Proxmox\Server\ProxmoxPowerClient;
use RuntimeException;

/** A server that had to be off for something didn't shut down in time. */
class ServerStillRunningException extends RuntimeException
{
    /** @param ?string $reason what Proxmox gave as the reason, for admins */
    public function __construct(public readonly ?string $reason = null)
    {
        parent::__construct(__("The server didn't shut down within :minutes minutes.", [
            'minutes' => intdiv(ProxmoxPowerClient::SHUTDOWN_TIMEOUT, 60),
        ]));
    }
}
