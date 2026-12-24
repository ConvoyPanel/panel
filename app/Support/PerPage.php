<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class PerPage
{
    public const DEFAULT = 50;

    public const MAX = 100;

    /**
     * The page size a list request asks for, held to what the list allows. At least one: a
     * negative limit is no limit, so `per_page=-1` would return the whole table.
     *
     * @throws ValidationException when it isn't a number
     */
    public static function from(Request $request, int $default = self::DEFAULT, int $max = self::MAX): int
    {
        // `page` is read by the paginator, which takes anything else as the first page: a script
        // with a mistake in it would read that one for ever.
        Validator::make($request->query(), ['page' => 'nullable|integer', 'per_page' => 'nullable|integer'])->validate();

        return $request->filled('per_page')
            ? min(max($request->integer('per_page'), 1), $max)
            : $default;
    }
}
