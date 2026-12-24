<?php

namespace App\Exceptions\Http\Server;

use App\Enums\Server\ServerLifecycle;
use App\Exceptions\HasErrorCode;
use App\Models\Server;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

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
     *
     * @param  bool  $isForSuspension  False where a suspension doesn't stand in the way, which is
     *                                 most of what an administrator does.
     */
    public function __construct(Server $server, bool $isForSuspension = true)
    {
        if ($isForSuspension && $server->isSuspended()) {
            $this->errorCode = 'server_suspended';

            parent::__construct(__('This server is suspended.'));

            return;
        }

        if ($server->lifecycle === ServerLifecycle::DEFERRED_OS_SELECTION) {
            $this->errorCode = 'guest_missing';
        }

        parent::__construct(match ($server->lifecycle) {
            ServerLifecycle::DEFERRED_OS_SELECTION => (new GuestMissingException($server))->getMessage(),
            ServerLifecycle::INSTALLING => __("This server isn't installed yet. Try again when that has finished."),
            ServerLifecycle::INSTALL_FAILED => __("This server's installation failed. Install it again first."),
            ServerLifecycle::RESTORING_BACKUP => __('This server is being restored from a backup. Try again when that has finished.'),
            ServerLifecycle::MIGRATING => __('This server is being migrated. Try again when that has finished.'),
            ServerLifecycle::MIGRATION_FAILED => __("This server's last migration failed. An administrator has to look at it first."),
            ServerLifecycle::DELETING => __('This server is being deleted.'),
            ServerLifecycle::DELETION_FAILED => __("This server couldn't be deleted. An administrator has to delete it again."),
            ServerLifecycle::READY => __('This server is busy with something else. Try again when that has finished.'),
        });
    }

    public function errorCode(): string
    {
        return $this->errorCode;
    }
}
