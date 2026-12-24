<?php

namespace App\Exceptions\Http\Server;

use App\Enums\Server\ServerLifecycle;
use App\Exceptions\HasErrorCode;
use App\Models\Server;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/** The server has no VM: it was never installed, or its node doesn't have the VM anymore. */
class GuestMissingException extends ConflictHttpException implements HasErrorCode
{
    public function __construct(Server $server)
    {
        parent::__construct(match (true) {
            $server->lifecycle === ServerLifecycle::DEFERRED_OS_SELECTION => __('This server has no operating system yet. Choose an image for it first.'),
            $server->lifecycle === ServerLifecycle::INSTALL_FAILED => __("This server's installation failed, so it has no virtual machine. Install it again first."),
            $server->lifecycle->isBusy() => __("The server has no virtual machine on its node. If it's still installing, try again when that finishes."),
            default => __("This server's virtual machine isn't on its node. An administrator has to restore it from a backup or delete the server."),
        });
    }

    public function errorCode(): string
    {
        return 'guest_missing';
    }
}
