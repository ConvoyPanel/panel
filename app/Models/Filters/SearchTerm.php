<?php

namespace App\Models\Filters;

use Illuminate\Support\Arr;

/**
 * The text a search filter was given, as it was typed.
 *
 * QueryBuilder splits every filter value at its commas and reads `true` and
 * `false` as booleans, for the filters that take a list. A search takes text,
 * and a list made it fail with "Array to string conversion", so a search for
 * "Lovelace, Ada" failed the request.
 */
final class SearchTerm
{
    public static function from(mixed $value): string
    {
        return implode(',', array_map(
            fn ($part): string => is_bool($part) ? ($part ? 'true' : 'false') : (string) $part,
            Arr::flatten((array) $value),
        ));
    }
}
