<?php

namespace App\Support\Jobs;

use App\Exceptions\Proxmox\RequestException;
use App\Exceptions\Service\Anchor\AnchorRequestException;
use Illuminate\Http\Client\ConnectionException;
use PDOException;
use Throwable;

/**
 * Whether a remote step that failed is worth trying again.
 *
 * An unreachable node, a proxy that couldn't get through and a cluster without
 * quorum pass on their own. Anything else is an answer: Proxmox or Anchor said
 * no, or the task ended in an error, and asking again gets the same reply.
 */
final class TransientFailure
{
    /** Not 500: Proxmox answers it for nearly every refusal, so its message decides. */
    private const STATUSES = [408, 425, 429, 502, 503, 504];

    /**
     * Proxmox's messages for a condition that passes. "Already exists" is one:
     * a create whose answer was lost shows up that way until Proxmox lists the
     * guest.
     */
    private const MESSAGES = '/no quorum|not ready|timed? ?out|can\'t lock file|is locked|got lock request|already exists|too many redirections|connection (?:refused|reset)|no route to host/i';

    public static function is(Throwable $exception): bool
    {
        return match (true) {
            $exception instanceof ConnectionException,
            $exception instanceof PDOException => true,
            $exception instanceof AnchorRequestException => $exception->isTransient(),
            $exception instanceof RequestException => self::isTransientResponse($exception),
            default => false,
        };
    }

    private static function isTransientResponse(RequestException $exception): bool
    {
        $status = $exception->response->status();

        return in_array($status, self::STATUSES, true)
            // pveproxy's own codes for a member it couldn't connect to.
            || ($status >= 595 && $status <= 599)
            || preg_match(self::MESSAGES, $exception->getMessage()) === 1;
    }
}
