<?php

namespace App\Exceptions\Service\Server;

use App\Enums\Server\FailureCause;
use App\Exceptions\HasErrorCode;
use App\Exceptions\Service\Server\Allocation\DiskResizeFailedException;
use App\Exceptions\Service\Server\Allocation\DiskUpdateFailedException;
use App\Support\FailureReason;
use Illuminate\Http\Client\ConnectionException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/**
 * Proxmox didn't take a change to a server's limits, so the panel didn't keep it either.
 */
class ServerBuildNotSavedException extends HttpException implements HasErrorCode
{
    public function __construct(Throwable $previous)
    {
        $reason = $previous->getMessage();

        $message = match (true) {
            $previous instanceof ConnectionException => "Nothing was saved because the node didn't answer. Try again once it's online.",
            FailureCause::classify($reason) === FailureCause::GuestLocked => 'Nothing was saved because the server is busy with another task on its node, such as a backup. Try again when it finishes.',
            $previous instanceof DiskResizeFailedException,
            $previous instanceof DiskUpdateFailedException => 'Nothing was saved. '.$reason,
            default => 'Nothing was saved because Proxmox refused the change: '.FailureReason::clean($reason),
        };

        parent::__construct(503, $message, $previous);
    }

    public function errorCode(): string
    {
        return 'server_build_not_saved';
    }
}
