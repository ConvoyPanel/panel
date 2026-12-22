<?php

namespace App\Exceptions\Outbound;

use RuntimeException;

class UnresolvedHostException extends RuntimeException
{
    public function __construct(string $host)
    {
        parent::__construct(__("Couldn't find an address for :host.", ['host' => $host]));
    }
}
