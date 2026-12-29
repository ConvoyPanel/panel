<?php

namespace App\Models\Filters;

use App\Http\QueryBuilderRequest;
use Illuminate\Database\Eloquent\Builder;
use Spatie\QueryBuilder\Filters\FiltersExact;

/**
 * An exact filter on text that a person or another system chose, such as an external ID.
 *
 * It's compared whole: a comma belongs to it, where QueryBuilder's own exact filter takes `a,b` for
 * a list and finds the record of `b`. For several, `filter[external_id][]=` is sent more than once.
 *
 * @see QueryBuilderRequest::setTextFilters()
 */
class FiltersExactText extends FiltersExact
{
    /** @param  bool  $isLowercase  whether the column only holds lowercase */
    public function __construct(private readonly bool $isLowercase = false)
    {
        parent::__construct();
    }

    public function __invoke(Builder $query, $value, string $property)
    {
        $values = array_map(
            fn (mixed $text): string => $this->isLowercase ? mb_strtolower(SearchTerm::from($text)) : SearchTerm::from($text),
            array_values((array) $value),
        );

        parent::__invoke($query, $values, $property);
    }
}
