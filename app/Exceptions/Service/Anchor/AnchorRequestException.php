<?php

namespace App\Exceptions\Service\Anchor;

use RuntimeException;
use Throwable;

/**
 * An Anchor refused a call, or could not be reached to make one.
 *
 * Thrown from inside queued jobs rather than from a request, so it is a plain
 * runtime exception: the deployment step records the message and the chain's
 * rollback runs. The message is written to be read by the operator whose
 * migration just stopped, because it is the only thing they will see.
 */
class AnchorRequestException extends RuntimeException
{
    /** @param  ?int  $status  what Anchor answered with, or null when the call got no answer */
    public function __construct(string $message = '', public readonly ?int $status = null, ?Throwable $previous = null)
    {
        parent::__construct($message, previous: $previous);
    }

    /**
     * Whether the same call may work later: it never got an answer, or the
     * answer was about Anchor's own state rather than the request.
     */
    public function isTransient(): bool
    {
        return $this->status === null
            ? $this->getPrevious() !== null
            : $this->status >= 500 || in_array($this->status, [408, 425, 429], true);
    }
}
