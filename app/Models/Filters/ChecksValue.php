<?php

namespace App\Models\Filters;

use App\Support\Api\QueryBuilder;

/**
 * A filter that some values can't match anything in, such as `abc` as an ID.
 *
 * {@see QueryBuilder} refuses those. An empty list would read as "there are none".
 */
interface ChecksValue
{
    /** What the filter takes instead, or null if the value is one. */
    public function problemWith(mixed $value): ?string;
}
