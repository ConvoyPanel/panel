<?php

namespace App\Casts;

use App\Support\StoredData;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use Spatie\LaravelData\Data;

/**
 * A nullable JSON column that holds a Data object, `StoredDataCast::class.':'.OveragePenaltyData::class`.
 * laravel-data's own cast would write the API's names. See {@see StoredData}.
 *
 * @template TData of Data
 *
 * @implements CastsAttributes<TData|null, TData|array<string, mixed>|null>
 */
class StoredDataCast implements CastsAttributes
{
    /** @param  class-string<TData>  $class */
    public function __construct(private string $class) {}

    public function get(Model $model, string $key, mixed $value, array $attributes): ?Data
    {
        return $value === null ? null : $this->class::from(json_decode($value, true));
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }

        return StoredData::toJson($value instanceof Data ? $value : $this->class::from($value));
    }
}
