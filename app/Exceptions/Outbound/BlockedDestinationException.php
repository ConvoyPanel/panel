<?php

namespace App\Exceptions\Outbound;

use RuntimeException;

/** A URL that leads to a private network, loopback or another address that isn't public. */
class BlockedDestinationException extends RuntimeException
{
    public function __construct(string $host)
    {
        parent::__construct(__(":host isn't a public address. To allow it, add it to OUTBOUND_ALLOWED_HOSTS in the panel's .env.", ['host' => $host]));
    }
}
