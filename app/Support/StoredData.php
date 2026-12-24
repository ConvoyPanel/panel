<?php

namespace App\Support;

use Spatie\LaravelData\Contracts\TransformableData;
use Spatie\LaravelData\Support\Transformation\TransformationContextFactory;

/**
 * A Data object as the panel keeps it for itself, in the database or the cache: with the names it
 * has in PHP. `toArray()` and `toJson()` give the API's snake_case ones, which `from()` doesn't read.
 */
final class StoredData
{
    /** @return array<string, mixed> */
    public static function toArray(TransformableData $data): array
    {
        return $data->transform(TransformationContextFactory::create()->withoutPropertyNameMapping());
    }

    public static function toJson(TransformableData $data): string
    {
        return json_encode(self::toArray($data), JSON_THROW_ON_ERROR);
    }
}
