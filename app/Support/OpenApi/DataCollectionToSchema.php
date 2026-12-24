<?php

namespace App\Support\OpenApi;

use Dedoc\Scramble\Extensions\TypeToSchemaExtension;
use Dedoc\Scramble\Support\Generator\Response;
use Dedoc\Scramble\Support\Generator\Types as OpenApi;
use Dedoc\Scramble\Support\Type\Generic;
use Dedoc\Scramble\Support\Type\Type;
use Spatie\LaravelData\DataCollection;

/** A list of Data objects. Returned from a controller it is wrapped in `data`, per `config/data.php`. */
class DataCollectionToSchema extends TypeToSchemaExtension
{
    public function shouldHandle(Type $type): bool
    {
        return $type instanceof Generic && $type->name === DataCollection::class;
    }

    /** @param  Generic  $type */
    public function toSchema(Type $type): OpenApi\Type
    {
        return (new OpenApi\ArrayType)->setItems($this->openApiTransformer->transform($type->templateTypes[1]));
    }

    /** @param  Generic  $type */
    public function toResponse(Type $type): Response
    {
        return LaravelDataToSchema::wrapped($this->toSchema($type));
    }
}
