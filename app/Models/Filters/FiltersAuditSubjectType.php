<?php

namespace App\Models\Filters;

use App\Data\Audit\AuditSubjectData;
use App\Models\AuditLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Spatie\QueryBuilder\Filters\Filter;

/**
 * A kind of record as the entries name it, such as `server`. The column has the model's class.
 *
 * @implements Filter<AuditLog>
 */
class FiltersAuditSubjectType implements ChecksValue, Filter
{
    public function problemWith(mixed $value): ?string
    {
        return in_array(null, self::classes($value), true)
            ? __("This filter takes a kind of record as an entry's subject names it, such as server or user.")
            : null;
    }

    public function __invoke(Builder $query, mixed $value, string $property): void
    {
        $query->whereIn('subject_type', array_filter(self::classes($value)));
    }

    /** @return list<?class-string> */
    private static function classes(mixed $value): array
    {
        return array_values(array_map(AuditSubjectData::classOf(...), array_filter(Arr::flatten([$value]), filled(...))));
    }
}
