<?php

namespace App\Exceptions\Http\Server;

use App\Exceptions\HasErrorCode;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * A placement flag was asked to clear by hand. It clears itself on the first
 * poll that finds its condition resolved, and clearing it earlier would only
 * last until the next poll raised it again.
 */
class FlagClearsItselfException extends ConflictHttpException implements HasErrorCode
{
    public function __construct()
    {
        parent::__construct("This flag can't be cleared by hand. It clears within a minute of the problem being fixed.");
    }

    public function errorCode(): string
    {
        return 'flag_clears_itself';
    }
}
