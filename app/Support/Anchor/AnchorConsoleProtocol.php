<?php

namespace App\Support\Anchor;

/**
 * The panel's half of closing consoles that are already open. A console token is only checked
 * when the console opens, so the agent has to be told when the access behind it ends.
 */
final class AnchorConsoleProtocol
{
    /** Close consoles by person, sign-in or VM (POST; what to close is in the token). */
    public const CLOSE = '/api/v1/console/close';

    /** An agent that reports this can close consoles. */
    public const CLOSE_CAPABILITY = 'console.close';

    public const TIMEOUT_SECONDS = 10;

    /** How a console token and a close name a sign-in. The session id itself is a credential. */
    public static function sessionClaim(string $sessionId): string
    {
        return hash('sha256', $sessionId);
    }
}
