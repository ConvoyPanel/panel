<?php

namespace App\Exceptions;

use Spatie\LaravelData\Data;

/** A refusal that also says what it is about, for a client that shows it its own way. */
interface HasErrorDetails extends HasErrorCode
{
    /** The error's `details`. Null leaves them out. */
    public function errorDetails(): ?Data;
}
