<?php

namespace App\Support;

use Illuminate\Support\Str;

/** A password the command line prints for someone to type once. */
final class TemporaryPassword
{
    public static function generate(): string
    {
        // Without the characters that read alike.
        return str_replace(
            ['0', 'O', '1', 'l', 'I'],
            ['8', 'P', '7', 'm', 'J'],
            Str::password(20, symbols: false),
        );
    }
}
