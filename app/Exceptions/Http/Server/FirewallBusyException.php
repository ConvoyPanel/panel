<?php

namespace App\Exceptions\Http\Server;

use App\Exceptions\HasErrorCode;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/** Other changes to the server's firewall rules took too long to finish. */
class FirewallBusyException extends ConflictHttpException implements HasErrorCode
{
    public function __construct()
    {
        parent::__construct(__('Another change to these firewall rules is still being saved. Try again in a moment.'));
    }

    public function errorCode(): string
    {
        return 'firewall_busy';
    }
}
