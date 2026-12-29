<?php

namespace App\Support\Api;

use App\Exceptions\Http\Api\UnknownParameterException;
use App\Http\Middleware\RefuseIgnoredListParameters;
use App\Http\QueryBuilderRequest;
use App\Models\Filters\ChecksValue;
use App\Models\Filters\FiltersExactText;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\Filters\FiltersPartial;
use Spatie\QueryBuilder\QueryBuilder as SpatieQueryBuilder;

/**
 * QueryBuilder that refuses what would otherwise quietly return the whole list.
 *
 * Spatie's skips a filter with an empty value. `filter[external_id]=` is what an integration sends
 * when its own field is blank, and it would take the first of every account for the one it asked
 * about. A filter that is `nullable()` keeps its meaning: rows without a value.
 *
 * An API token is also told about a parameter the list doesn't read, such as `external_id=` without
 * the brackets. The panel's own requests aren't: a bookmark can carry one it no longer has.
 *
 * @template TModel of Model
 *
 * @extends SpatieQueryBuilder<TModel>
 */
class QueryBuilder extends SpatieQueryBuilder
{
    private const PARAMETERS = ['page', 'per_page', 'sort', 'filter', 'include'];

    /** The calls that run the query. */
    private const READS = ['get', 'paginate', 'simplePaginate', 'cursorPaginate', 'cursor', 'lazy'];

    /** @param  Builder<TModel>|Relation<TModel, *, *>  $subject */
    public function __construct(Builder|Relation $subject, ?Request $request = null)
    {
        parent::__construct($subject, $request);

        if (TokenRequest::is($this->request) && ($unknown = array_diff(array_keys($this->request->query->all()), self::PARAMETERS)) !== []) {
            throw UnknownParameterException::named(array_values(array_map(strval(...), $unknown)));
        }
    }

    protected function ensureAllFiltersExist(): void
    {
        // Without a name in brackets it isn't a filter, and nothing would be filtered.
        if ($this->request->query->has('filter') && ! is_array($this->request->query('filter'))) {
            throw ValidationException::withMessages([
                'filter' => __('Name the field to filter by, as in filter[name]=web.'),
            ]);
        }

        // Before anything reads their values.
        if ($this->request instanceof QueryBuilderRequest) {
            $this->request->setTextFilters($this->allowedFilters
                ->filter(fn (AllowedFilter $filter): bool => $this->takesText($filter))
                ->map(fn (AllowedFilter $filter) => $filter->getName())
                ->values()
                ->all());
        }

        parent::ensureAllFiltersExist();

        $empty = $this->allowedFilters->filter(
            fn (AllowedFilter $filter): bool => $this->isFilterRequested($filter)
                && ! $this->isNullable($filter)
                && $this->isEmpty($this->request->filters()->get($filter->getName())),
        );

        if ($empty->isNotEmpty()) {
            throw ValidationException::withMessages($empty->mapWithKeys(fn (AllowedFilter $filter): array => [
                "filter.{$filter->getName()}" => __('This filter is empty. Leave it out to list everything.'),
            ])->all());
        }

        $problems = [];

        foreach ($this->allowedFilters as $filter) {
            $class = $filter->getFilterClass();
            $problem = $class instanceof ChecksValue && $this->isFilterRequested($filter)
                ? $class->problemWith($this->request->filters()->get($filter->getName()))
                : null;

            if ($problem !== null) {
                $problems["filter.{$filter->getName()}"] = $problem;
            }
        }

        if ($problems !== []) {
            throw ValidationException::withMessages($problems);
        }
    }

    /**
     * @param  string  $name
     * @param  array<mixed>  $arguments
     */
    public function __call($name, $arguments)
    {
        if (in_array($name, self::READS, true) && TokenRequest::is($this->request)) {
            $this->refuseWhatNobodyRead();
            // On the request itself: this one is a copy.
            RefuseIgnoredListParameters::markChecked(request());
        }

        return parent::__call($name, $arguments);
    }

    /** A list that allows no filters, sorts or includes never looks at them, so they'd be dropped. */
    private function refuseWhatNobodyRead(): void
    {
        if (! isset($this->allowedFilters) && $this->request->query->has('filter')) {
            $this->allowedFilters([]);
        }

        if (! isset($this->allowedSorts) && $this->request->sorts()->isNotEmpty()) {
            $this->allowedSorts([]);
        }

        if (! isset($this->allowedIncludes) && $this->request->includes()->isNotEmpty()) {
            $this->allowedIncludes([]);
        }
    }

    private function isEmpty(mixed $value): bool
    {
        return array_filter(Arr::flatten([$value]), fn (mixed $item): bool => $item !== null && $item !== '') === [];
    }

    /** Whether a value is one text, commas included, and not a list: a part of a name, or a whole external ID. */
    private function takesText(AllowedFilter $filter): bool
    {
        return $filter->getFilterClass() instanceof FiltersPartial || $filter->getFilterClass() instanceof FiltersExactText;
    }

    private function isNullable(AllowedFilter $filter): bool
    {
        // The package has no getter for it.
        return (fn () => $this->nullable)->call($filter);
    }
}
