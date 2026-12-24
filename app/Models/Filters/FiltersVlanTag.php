<?php

namespace App\Models\Filters;

use App\Support\Database\ColumnValue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Spatie\QueryBuilder\Filters\Filter;

/**
 * The VLAN that goes with `filter[network_interface_id]`. The controller reads the two together, so
 * this only checks the value.
 *
 * @implements Filter<Model>
 */
class FiltersVlanTag implements ChecksValue, Filter
{
    public function problemWith(mixed $value): ?string
    {
        $tag = ColumnValue::integer($value);

        return $tag === null || $tag < 1 || $tag > 4094 ? __('This filter takes a VLAN tag from 1 to 4094.') : null;
    }

    public function __invoke(Builder $query, mixed $value, string $property): void {}
}
