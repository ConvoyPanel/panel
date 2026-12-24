<?php

namespace App\Exceptions\Http\Server;

use App\Exceptions\HasErrorCode;
use App\Models\Server;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Throwable;

class ServerUnavailableException extends ConflictHttpException implements HasErrorCode
{
    private string $errorCode = 'server_busy';

    /**
     * Thrown when a server cannot serve the request right now.
     *
     * Two independent reasons can put it here -- an administrative suspension, or a lifecycle
     * stage that isn't finished -- so both are checked. Suspension is reported first because
     * it is the one the operator chose and the one the user has to act on; a suspended server
     * mid-install is still, to its owner, a suspended server.
     */
    public function __construct(Server $server, ?Throwable $previous = null)
    {
        $message = __('This server is busy with something else. Try again when that has finished.');
        if ($server->isSuspended()) {
            $message = __('This server is suspended.');
            $this->errorCode = 'server_suspended';
        } elseif (! $server->isInstalled()) {
            $message = __("This server isn't installed yet. Try again when that has finished.");
        }

        parent::__construct($message, $previous);
    }

    public function errorCode(): string
    {
        return $this->errorCode;
    }
}
