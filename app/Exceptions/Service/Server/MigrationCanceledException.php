<?php

namespace App\Exceptions\Service\Server;

use RuntimeException;

/** Ends a migration's chain, whose failure handling then undoes the move. */
class MigrationCanceledException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('The migration was canceled.');
    }
}
