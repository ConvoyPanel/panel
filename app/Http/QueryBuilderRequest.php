<?php

namespace App\Http;

use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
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
    /** @var list<string> */
    private array $textFilters = [];

    /**
     * The filters that take text, which is one value with a comma in it too.
     *
     * The package splits every value at its commas and reads `true` as a boolean. For an ID or a
     * name that someone else chose, that finds the records of another.
     *
     * @param  list<string>  $names
     */
    public function setTextFilters(array $names): void
    {
        $this->textFilters = $names;
    }

    public function filters(): Collection
    {
        $filters = parent::filters();

        if ($filters->isEmpty()) {
            return $filters;
        }

        $given = $this->getRequestData(config('query-builder.parameters.filter', 'filter'));

        return $filters->map(fn (mixed $value, string|int $name) => in_array((string) $name, $this->textFilters, true)
            ? (is_array($given[$name]) ? Arr::flatten($given[$name]) : $given[$name])
            : $value);
    }

    protected function getFilterValue(mixed $value): mixed
    {
        $value = parent::getFilterValue($value);

        return is_array($value) ? Arr::flatten($value) : $value;
    }
}
