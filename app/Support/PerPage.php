<?php

namespace App\Support;

use Illuminate\Http\Request;

class PerPage
{
    /**
     * The page size a list request asks for, held to what the list allows. At least one: a
     * negative limit is no limit, so `per_page=-1` would return the whole table.
     */
    public static function from(Request $request, int $default = 50, int $max = 100): int
    {
        return $request->filled('per_page')
            ? min(max($request->integer('per_page'), 1), $max)
            : $default;
    }
}
