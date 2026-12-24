<?php

namespace App\Data\Transformers;

use Spatie\LaravelData\Support\DataProperty;
use Spatie\LaravelData\Support\Transformation\TransformationContext;
use Spatie\LaravelData\Transformers\Transformer;
use stdClass;

/**
 * Keeps a map a JSON object when it's empty. PHP writes an empty array as `[]`, which a typed
 * client can't read into the object it is the rest of the time.
 */
final class JsonObjectTransformer implements Transformer
{
    public function transform(DataProperty $property, mixed $value, TransformationContext $context): mixed
    {
        return $value === [] ? new stdClass : $value;
    }
}
