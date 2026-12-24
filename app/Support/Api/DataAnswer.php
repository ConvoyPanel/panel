<?php

namespace App\Support\Api;

use Spatie\LaravelData\Contracts\BaseData;
use Spatie\LaravelData\Contracts\TransformableData;
use Spatie\LaravelData\Contracts\WrappableData;
use Spatie\LaravelData\Resolvers\TransformedDataResolver;
use Spatie\LaravelData\Support\Transformation\TransformationContext;
use Spatie\LaravelData\Support\Wrapping\WrapExecutionType;

/**
 * Puts the answer in `data`, and nothing inside it.
 *
 * laravel-data also wraps each list directly in an object that is returned by itself, but not the
 * same list when the object comes in a list, so `steps` was `{"data": [...]}` in one answer and
 * `[...]` in another.
 */
class DataAnswer extends TransformedDataResolver
{
    public function execute(BaseData&TransformableData $data, TransformationContext $context): array
    {
        $isAnswer = $context->wrapExecutionType->shouldExecute();

        if ($context->wrapExecutionType !== WrapExecutionType::Disabled) {
            $context = (clone $context)->setWrapExecutionType(WrapExecutionType::Disabled);
        }

        $transformed = parent::execute($data, $context);

        return $isAnswer && $data instanceof WrappableData ? $data->getWrap()->wrap($transformed) : $transformed;
    }
}
