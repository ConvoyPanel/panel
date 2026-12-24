<?php

namespace App\Support\OpenApi;

use App\Support\Api\Area;
use Dedoc\Scramble\Support\Generator\Combined\AllOf;
use Dedoc\Scramble\Support\Generator\Combined\AnyOf;
use Dedoc\Scramble\Support\Generator\OpenApi;
use Dedoc\Scramble\Support\Generator\Operation;
use Dedoc\Scramble\Support\Generator\Parameter;
use Dedoc\Scramble\Support\Generator\Reference;
use Dedoc\Scramble\Support\Generator\Response;
use Dedoc\Scramble\Support\Generator\Schema;
use Dedoc\Scramble\Support\Generator\Types\ArrayType;
use Dedoc\Scramble\Support\Generator\Types\MixedType;
use Dedoc\Scramble\Support\Generator\Types\ObjectType;
use Dedoc\Scramble\Support\Generator\Types\StringType;
use Dedoc\Scramble\Support\Generator\Types\Type;
use Illuminate\Support\Str;

/**
 * Gives every endpoint a name, and every description a text for whoever calls the API instead of
 * the comment it came from. See PublicText for what is kept and ReferenceCatalog for the rest.
 */
final class ReferenceText
{
    /** @param  'application'|'client'  $api */
    public function __construct(private readonly string $api) {}

    public function __invoke(OpenApi $document): void
    {
        $this->describeErrors($document);
        $document->info->description .= "\n\n## Errors\n\n".ErrorCatalog::table($this->api);

        foreach ($document->components->schemas as $name => $schema) {
            $this->describe($schema, class_basename(str_replace('.', '\\', (string) $name)));
        }

        foreach ($document->components->responses as $response) {
            $this->describeResponse($response);
        }

        foreach ($document->paths as $path) {
            $path->path = self::snakePath($path->path);

            foreach ($path->operations as $operation) {
                $this->describeOperation($operation);
            }
        }
    }

    /** Scramble names what is in a path after the controller's arguments. */
    private static function snakePath(string $path): string
    {
        return (string) preg_replace_callback('/\{\w+/', fn (array $match) => Str::snake($match[0]), $path);
    }

    /**
     * One schema for every error, and a `default` answer for the statuses Scramble can't see in the
     * code. Its own schemas, one per exception, don't have the `code`.
     */
    private function describeErrors(OpenApi $document): void
    {
        $error = $document->components->addSchema('Error', Schema::fromType(
            (new ObjectType)
                ->addProperty('message', (new StringType)->setDescription('What went wrong, for people. It can change between releases.'))
                ->addProperty('code', (new StringType)->setDescription('What went wrong, for programs. The codes are listed at the start of this reference.'))
                ->addProperty('errors', (new ObjectType)
                    ->setDescription("What's wrong with each field, for a 422 about fields.")
                    ->additionalProperties((new ArrayType)->setItems(new StringType)))
                ->addProperty('details', (new ObjectType)
                    ->setDescription('What a few of the codes are about.')
                    ->additionalProperties(new MixedType))
                ->setRequired(['message', 'code']),
        ));

        $answers = $document->components->responses;

        foreach ($document->paths as $path) {
            foreach ($path->operations as $operation) {
                $operation->addResponse(Response::make('default')->setDescription('Another error'));
                $answers = [...$answers, ...($operation->responses ?? [])];
            }
        }

        foreach ($answers as $answer) {
            if ($answer instanceof Response && ($answer->code === 'default' || $answer->code >= 400)) {
                $answer->content = [];
                $answer->setContent('application/json', $error);
            }
        }
    }

    private function describeOperation(Operation $operation): void
    {
        $operation->path = self::snakePath($operation->path);
        $method = strtoupper($operation->method);
        // The base path is still on it here: `api/application/v1/servers`.
        $path = '/'.Area::pathIn(ltrim($operation->path, '/'));
        [$summary, $description] = array_pad(ReferenceCatalog::OPERATIONS["{$method} {$path}"] ?? [], 2, null);

        $operation->summary($summary ?? OperationName::for($method, $path));
        $operation->description($description ?? '');

        foreach ($operation->parameters as $parameter) {
            if ($parameter instanceof Parameter) {
                $parameter->name = $parameter->in === 'path' ? Str::snake($parameter->name) : $parameter->name;
                $parameter->description = PublicText::from($parameter->description);
                $this->describe($parameter->schema, null);
            }
        }

        if ($operation->requestBodyObject !== null && ! $operation->requestBodyObject instanceof Reference) {
            foreach ($operation->requestBodyObject->content as $schema) {
                $this->describe($schema, null);
            }
        }

        foreach ($operation->responses ?? [] as $response) {
            $this->describeResponse($response);
        }
    }

    private function describeResponse(mixed $response): void
    {
        if (! $response instanceof Response) {
            return;
        }

        foreach ($response->content as $content) {
            $this->describe($content->schema ?? $content, null);
        }
    }

    /** A list as its rule reads to Scramble, which is an object with keys of the caller's own. */
    private static function asMap(mixed $property): ObjectType
    {
        $type = $property instanceof Schema ? $property->type : $property;
        $map = (new ObjectType)->additionalProperties(new StringType);
        $map->description = $type->description;

        return $map->nullable($type->nullable);
    }

    /** @param  ?string  $at  The schema and the property in it, for one that has a name. */
    private function describe(mixed $node, ?string $at, bool $isItem = false): void
    {
        $type = $node instanceof Schema ? $node->type : $node;

        if (! $type instanceof Type) {
            return;
        }

        $type->description = ! $isItem && isset(ReferenceCatalog::FIELDS[$at])
            ? ReferenceCatalog::FIELDS[$at]
            : PublicText::from($type->description);

        // A reference is described by its own component.
        if ($type instanceof Reference) {
            return;
        }

        if ($type instanceof ArrayType) {
            $this->describe($type->items, $at, isItem: true);
            array_map(fn (mixed $item) => $this->describe($item, null), $type->prefixItems);
        }

        if ($type instanceof AnyOf || $type instanceof AllOf) {
            array_map(fn (mixed $item) => $this->describe($item, null), $type->items);
        }

        if ($type instanceof ObjectType) {
            foreach ($type->properties as $name => $property) {
                if ($at !== null && in_array("{$at}.{$name}", ReferenceCatalog::MAPS, true)) {
                    $type->properties[$name] = $property = self::asMap($property);
                }

                $this->describe($property, $at === null ? null : "{$at}.{$name}");
            }

            $this->describe($type->additionalProperties, null);
        }
    }
}
