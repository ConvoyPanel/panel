<?php

namespace App\Support\OpenApi;

use DateTimeInterface;
use Dedoc\Scramble\Extensions\TypeToSchemaExtension;
use Dedoc\Scramble\Infer\Services\FileNameResolver;
use Dedoc\Scramble\PhpDoc\PhpDocTypeHelper;
use Dedoc\Scramble\Support\Generator\ClassBasedReference;
use Dedoc\Scramble\Support\Generator\Combined\AnyOf;
use Dedoc\Scramble\Support\Generator\Reference;
use Dedoc\Scramble\Support\Generator\Response;
use Dedoc\Scramble\Support\Generator\Schema;
use Dedoc\Scramble\Support\Generator\Types as OpenApi;
use Dedoc\Scramble\Support\PhpDoc;
use Dedoc\Scramble\Support\Type\ArrayType;
use Dedoc\Scramble\Support\Type\Generic;
use Dedoc\Scramble\Support\Type\KeyedArrayType;
use Dedoc\Scramble\Support\Type\ObjectType;
use Dedoc\Scramble\Support\Type\Type;
use Dedoc\Scramble\Support\Type\Union;
use Illuminate\Support\Str;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionProperty;
use ReflectionUnionType;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Attributes\MapName;
use Spatie\LaravelData\Attributes\MapOutputName;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\DataCollection;
use Spatie\LaravelData\Lazy;
use Spatie\LaravelData\Mappers\SnakeCaseMapper;
use Spatie\LaravelData\Optional;
use Spatie\TypeScriptTransformer\Attributes\LiteralTypeScriptType;

/**
 * Describes a spatie/laravel-data object the way it goes over the wire.
 *
 * Every response in this API is a Data object, and Scramble's own support for them is a paid
 * add-on, so without this the reference would show `{}` for nearly every endpoint. Read from the
 * promoted constructor properties, which is what laravel-data serializes:
 *
 * - `Optional` and `Lazy` members make a property optional, since they are left out unless set
 *   or loaded.
 * - `array` takes its items from `#[DataCollectionOf]` or its `@var` docblock, where
 *   `array<string, T>` is an object.
 * - Nested Data objects and enums become `$ref`s to their own components.
 * - A Data object returned from a controller is wrapped in `data`, per `config/data.php`, and so
 *   is each list of Data objects directly in it. Lists further down aren't.
 */
class LaravelDataToSchema extends TypeToSchemaExtension
{
    /** Marks a response laravel-data makes, which picks its own status. See CreatedStatus. */
    public const FROM_DATA = 'fromData';

    public function shouldHandle(Type $type): bool
    {
        return $type instanceof ObjectType
            && class_exists($type->name)
            && is_a($type->name, Data::class, true);
    }

    /** @param  ObjectType  $type */
    public function toSchema(Type $type): OpenApi\Type
    {
        return $this->describe($type, isReturned: false);
    }

    private function describe(ObjectType $type, bool $isReturned): OpenApi\ObjectType
    {
        $class = new ReflectionClass($type->name);
        $schema = new OpenApi\ObjectType;
        $snakeCase = $this->outputsSnakeCase($class);

        foreach ($class->getConstructor()?->getParameters() ?? [] as $parameter) {
            if (! $parameter->isPromoted()) {
                continue;
            }

            $property = $class->getProperty($parameter->getName());
            [$propertySchema, $optional] = $this->propertySchema($property, $isReturned);
            $name = $this->outputName($property, $snakeCase);

            $schema->addProperty($name, $propertySchema);

            if (! $optional) {
                $schema->addRequired([$name]);
            }
        }

        return $schema;
    }

    public function reference(ObjectType $type): Reference
    {
        return ClassBasedReference::create('schemas', $type->name, $this->components);
    }

    /** @param  ObjectType  $type */
    public function toResponse(Type $type): Response
    {
        if ($type->getAttribute(DataMethodReturnType::BARE)) {
            return Response::make(200)->setContent('application/json', Schema::fromType($this->openApiTransformer->transform($type)));
        }

        $response = self::wrapped($this->holdsLists($type)
            ? $this->describe($type, isReturned: true)
            : $this->openApiTransformer->transform($type));

        if ($status = $type->getAttribute(DataMethodReturnType::STATUS)) {
            $response->setCode($status)->setAttribute(self::FROM_DATA, false);
        }

        return $response;
    }

    public static function wrapped(OpenApi\Type $schema): Response
    {
        $key = (string) config('data.wrap', 'data');
        $response = Response::make(200)->setContent('application/json', Schema::fromType(
            (new OpenApi\ObjectType)->addProperty($key, $schema)->setRequired([$key]),
        ));
        $response->setAttribute(self::FROM_DATA, true);

        return $response;
    }

    /** Whether it has a list of Data objects itself, which comes wrapped when it is returned. */
    private function holdsLists(ObjectType $type): bool
    {
        foreach ((new ReflectionClass($type->name))->getConstructor()?->getParameters() ?? [] as $parameter) {
            if ($parameter->isPromoted() && $this->isWrappedList($parameter->getDeclaringClass()->getProperty($parameter->getName()))) {
                return true;
            }
        }

        return false;
    }

    /** @return array{OpenApi\Type, bool} the schema, and whether the property may be absent */
    private function propertySchema(ReflectionProperty $property, bool $isReturned): array
    {
        $reflected = $property->getType();
        $members = $reflected instanceof ReflectionUnionType ? $reflected->getTypes() : [$reflected];
        $nullable = $reflected?->allowsNull() ?? true;
        $optional = false;
        $schemas = [];

        foreach ($members as $member) {
            if (! $member instanceof ReflectionNamedType) {
                $schemas[] = new OpenApi\MixedType;

                continue;
            }

            $name = $member->getName();

            if (is_a($name, Optional::class, true) || is_a($name, Lazy::class, true)) {
                $optional = true;

                continue;
            }

            if ($name === 'null') {
                continue;
            }

            $schemas[] = $this->schemaFor($property, $name, $isReturned);
        }

        $schema = match (count($schemas)) {
            0 => new OpenApi\MixedType,
            1 => $schemas[0],
            default => (new AnyOf)->setItems($schemas),
        };

        if ($nullable && ! $schema instanceof OpenApi\MixedType) {
            $schema->nullable(true);
        }

        if ($description = $this->description($property)) {
            $schema->setDescription($description);
        }

        return [$schema, $optional];
    }

    private function schemaFor(ReflectionProperty $property, string $name, bool $isReturned): OpenApi\Type
    {
        return match (true) {
            $name === 'int' => new OpenApi\IntegerType,
            $name === 'float' => new OpenApi\NumberType,
            $name === 'string' => new OpenApi\StringType,
            $name === 'bool' => new OpenApi\BooleanType,
            $name === 'array', is_a($name, DataCollection::class, true) => $this->listSchema($property, $isReturned),
            is_a($name, DateTimeInterface::class, true) => (new OpenApi\StringType)->format('date-time'),
            class_exists($name) || enum_exists($name) => $this->openApiTransformer->transform(new ObjectType($name)),
            default => new OpenApi\MixedType,
        };
    }

    private function listSchema(ReflectionProperty $property, bool $isReturned): OpenApi\Type
    {
        $type = $this->documentedType($property);

        if ($type === null) {
            return (new OpenApi\ArrayType)->setItems(new OpenApi\MixedType);
        }

        $schema = $this->openApiTransformer->transform($type);

        if ($isReturned && $this->isWrappedList($property)) {
            $key = (string) config('data.wrap', 'data');

            return (new OpenApi\ObjectType)->addProperty($key, $schema)->setRequired([$key]);
        }

        return $schema;
    }

    private function isWrappedList(ReflectionProperty $property): bool
    {
        $type = $this->documentedType($property);

        return $property->getAttributes(Unwrapped::class) === []
            && $property->getAttributes(LiteralTypeScriptType::class) === []
            && $type instanceof ArrayType
            && $type->value instanceof ObjectType
            && is_a($type->value->name, Data::class, true);
    }

    /** What an array or a collection holds, from `#[DataCollectionOf]` or the `@var` docblock. */
    private function documentedType(ReflectionProperty $property): ?Type
    {
        foreach ($property->getAttributes(DataCollectionOf::class) as $attribute) {
            return new ArrayType(new ObjectType($attribute->newInstance()->class));
        }

        // A list that is a plain array on purpose, so that laravel-data doesn't wrap it, names its
        // items for TypeScript only: `App.Data.Server.ServerHostKeyData[]`.
        foreach ($property->getAttributes(LiteralTypeScriptType::class) as $attribute) {
            $item = str_replace('.', '\\', Str::before((string) $attribute->getArguments()[0], '[]'));

            if (class_exists($item)) {
                return new ArrayType(new ObjectType($item));
            }
        }

        $class = $property->getDeclaringClass();
        $names = FileNameResolver::createForFile((string) $class->getFileName());
        $tag = array_values(PhpDoc::parse((string) $property->getDocComment() ?: '/** */', $names)->getVarTagValues())[0] ?? null;

        // Otherwise the constructor's `@param`.
        foreach ($tag === null ? PhpDoc::parse((string) $class->getConstructor()?->getDocComment() ?: '/** */', $names)->getParamTagValues() : [] as $param) {
            if ($param->parameterName === '$'.$property->getName()) {
                $tag = $param;
            }
        }

        if ($tag === null) {
            return null;
        }

        $type = PhpDocTypeHelper::toType($tag->type);

        foreach ($type instanceof Union ? $type->types : [$type] as $member) {
            if ($member instanceof Generic && $member->name === DataCollection::class) {
                return new ArrayType($member->templateTypes[1]);
            }

            if ($member instanceof ArrayType || $member instanceof KeyedArrayType) {
                return $member;
            }
        }

        return null;
    }

    private function outputsSnakeCase(ReflectionClass $class): bool
    {
        foreach ([...$class->getAttributes(MapOutputName::class), ...$class->getAttributes(MapName::class)] as $attribute) {
            $arguments = $attribute->getArguments();
            $output = $arguments['output'] ?? $arguments[1] ?? $arguments['input'] ?? $arguments[0] ?? null;

            if ($output === SnakeCaseMapper::class) {
                return true;
            }
        }

        return false;
    }

    private function outputName(ReflectionProperty $property, bool $snakeCase): string
    {
        foreach ([...$property->getAttributes(MapOutputName::class), ...$property->getAttributes(MapName::class)] as $attribute) {
            $arguments = $attribute->getArguments();
            $output = $arguments['output'] ?? $arguments[1] ?? $arguments['input'] ?? $arguments[0] ?? null;

            if (is_string($output) && ! class_exists($output)) {
                return $output;
            }
        }

        return $snakeCase ? (new SnakeCaseMapper)->map($property->getName()) : $property->getName();
    }

    /** The first line of prose in the property's docblock, if it has one. */
    private function description(ReflectionProperty $property): ?string
    {
        $doc = preg_replace(['#^\s*/\*\*#', '#\*/\s*$#'], '', (string) $property->getDocComment());
        $lines = array_map(fn (string $line) => trim(ltrim(trim($line), '*')), explode("\n", (string) $doc));
        $prose = array_filter($lines, fn (string $line) => $line !== '' && ! str_starts_with($line, '@'));

        return $prose === [] ? null : implode(' ', $prose);
    }
}
