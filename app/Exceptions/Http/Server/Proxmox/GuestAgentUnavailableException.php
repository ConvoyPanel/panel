<?php

namespace App\Exceptions\Http\Server\Proxmox;

use App\Exceptions\HasErrorCode;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Throwable;

class GuestAgentUnavailableException extends ConflictHttpException implements HasErrorCode
{
    /**
     * @param  bool  $isServerStopped  The VM isn't running, as opposed to running without an agent
     *                                 that answers. Callers that tell the person what to do next
     *                                 need the difference: start the server, or start the agent.
     */
    public function __construct(
        string $message,
        ?Throwable $previous = null,
        public readonly bool $isServerStopped = false,
    ) {
        parent::__construct($message, $previous);
    }

    public function errorCode(): string
    {
        return 'guest_agent_unavailable';
    }
}
