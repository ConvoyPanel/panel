<?php

namespace App\Exceptions\Http\Server;

use App\Exceptions\HasErrorCode;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/** The server's node answers, but doesn't have its VM anymore. */
class GuestMissingException extends ConflictHttpException implements HasErrorCode
{
    public function __construct()
    {
        parent::__construct(__("This server's virtual machine isn't on its node. An administrator has to restore it from a backup or delete the server."));
    }

    public function errorCode(): string
    {
        return 'guest_missing';
    }
}
