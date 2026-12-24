<?php

namespace App\Exceptions\Outbound;

use RuntimeException;

/** A URL that redirects without end, or to something other than a web address. */
class BadRedirectException extends RuntimeException
{
    public static function endless(): self
    {
        return new self(__('The link redirects too many times.'));
    }

    public static function notToTheWeb(): self
    {
        return new self(__("The link redirects to an address that isn't http or https."));
    }
}
