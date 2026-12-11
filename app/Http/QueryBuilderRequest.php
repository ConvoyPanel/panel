<?php

namespace App\Http;

use Illuminate\Support\Arr;
use Spatie\QueryBuilder\QueryBuilderRequest as BaseQueryBuilderRequest;

/**
 * QueryBuilder's view of the request, with each filter's value a single value
 * or a flat list of them.
 *
 * `filter[name][a][b]=x` nests a value deeper than any filter reads, and the
 * filters that build text from it failed the request with "Array to string
 * conversion".
 */
class QueryBuilderRequest extends BaseQueryBuilderRequest
{
    protected function getFilterValue(mixed $value): mixed
    {
        $value = parent::getFilterValue($value);

        return is_array($value) ? Arr::flatten($value) : $value;
    }
}
