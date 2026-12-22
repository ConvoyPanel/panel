<?php

namespace App\Exceptions\Http\Server;

use App\Exceptions\HasErrorCode;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class ServerSuspendedException extends ConflictHttpException implements HasErrorCode
{
    public function __construct()
    {
        parent::__construct(__('This server is suspended. Unsuspend it before you start it.'));
    }

    public function errorCode(): string
    {
        return 'server_suspended';
    }
}
