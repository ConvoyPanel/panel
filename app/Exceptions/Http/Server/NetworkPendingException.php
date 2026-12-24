<?php

namespace App\Exceptions\Http\Server;

use App\Exceptions\HasErrorCode;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/** The server moved, and its VM still has the bridge or the addresses of the node it left. */
class NetworkPendingException extends ConflictHttpException implements HasErrorCode
{
    public function __construct()
    {
        parent::__construct(__("Convoy couldn't write this server's network settings after it was moved, so it can't be started. An administrator can try again on the server's page."));
    }

    public function errorCode(): string
    {
        return 'network_pending';
    }
}
