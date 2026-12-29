<?php

namespace Tests\Support;

use Dedoc\Scramble\Generator;
use Dedoc\Scramble\Scramble;
use Illuminate\Testing\TestResponse;

/**
 * The generated OpenAPI document of one API, and whether a response is what it says.
 *
 * Checks the parts of JSON Schema the document uses, and is stricter in one way: a property the
 * document doesn't mention is a problem too.
 */
final class OpenApiDocument
{
    /** @var array<string, self> generating one takes some seconds, so a run shares them */
    private static array $documents = [];

    /** @param array<string, mixed> $spec */
    private function __construct(public readonly array $spec) {}

    /** @param 'default'|'client' $api */
    public static function for(string $api = 'default'): self
    {
        return self::$documents[$api] ??= new self(json_decode(
            json_encode(app(Generator::class)(Scramble::getGeneratorConfig($api))),
            true,
        ));
    }

    /** @return array<string, array<string, mixed>> every operation, by `GET /servers` */
    public function operations(): array
    {
        $operations = [];

        foreach ($this->spec['paths'] as $path => $methods) {
            foreach (array_intersect_key($methods, array_flip(['get', 'post', 'put', 'patch', 'delete'])) as $method => $operation) {
                $operations[strtoupper($method).' '.$path] = $operation;
            }
        }

        return $operations;
    }

    /** @return list<string> what the response has that `$operation` doesn't say, or the reverse */
    public function problems(string $operation, TestResponse $response): array
    {
        $documented = $this->operations()[$operation] ?? null;
        $status = (string) $response->status();

        if ($documented === null) {
            return ['is not documented'];
        }

        // Errors have one shape, so an operation doesn't list every status it can fail with.
        $response->status() >= 400 && $documented['responses'] += [$status => $documented['responses']['default']];

        if (! isset($documented['responses'][$status])) {
            return ["answers {$status}, documented are ".implode(', ', array_keys($documented['responses'])).': '.substr((string) $response->getContent(), 0, 200)];
        }

        $answer = $this->resolve($documented['responses'][$status]);
        $schema = $answer['content']['application/json']['schema'] ?? null;

        if ($schema === null) {
            return $response->getContent() === '' ? [] : ['has a body the document leaves out'];
        }

        return array_values(array_unique($this->compare($schema, json_decode($response->getContent()), '$')));
    }

    /**
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     */
    public function resolve(array $schema): array
    {
        while (isset($schema['$ref'])) {
            // Of two schemas with one name, the names have dots in them.
            $schema = data_get($this->spec, explode('/', substr($schema['$ref'], 2)));
        }

        return $schema;
    }

    /**
     * @param  array<string, mixed>  $schema
     * @return list<string>
     */
    private function compare(array $schema, mixed $value, string $at): array
    {
        $schema = $this->resolve($schema);

        foreach (['anyOf', 'oneOf'] as $key) {
            if (isset($schema[$key])) {
                $problems = array_map(fn (array $option): array => $this->compare($option, $value, $at), $schema[$key]);
                usort($problems, fn (array $a, array $b): int => count($a) <=> count($b));

                return $problems[0];
            }
        }

        $types = (array) ($schema['type'] ?? []);

        if ($types !== [] && array_intersect($types, $this->typesOf($value)) === []) {
            return ["{$at} is ".$this->typesOf($value)[0].', documented as '.implode('|', $types)];
        }

        if ($value === null) {
            return [];
        }

        if ((isset($schema['enum']) && ! in_array($value, $schema['enum'], true))
            || (array_key_exists('const', $schema) && $schema['const'] !== $value)) {
            return ["{$at} is ".json_encode($value).', which is not among the documented values'];
        }

        if (is_array($value)) {
            $items = $schema['items'] ?? [];

            return array_merge(...array_map(fn (mixed $item): array => $this->compare($items, $item, "{$at}[]"), $value), ...[[]]);
        }

        return is_object($value) ? $this->compareObject($schema, get_object_vars($value), $at) : [];
    }

    /**
     * @param  array<string, mixed>  $schema
     * @param  array<string, mixed>  $value
     * @return list<string>
     */
    private function compareObject(array $schema, array $value, string $at): array
    {
        $properties = $schema['properties'] ?? [];
        $problems = array_map(
            fn (string $name): string => "{$at}.{$name} is missing",
            array_values(array_diff($schema['required'] ?? [], array_keys($value))),
        );

        foreach ($value as $name => $item) {
            $documented = $properties[$name] ?? $schema['additionalProperties'] ?? ($properties === [] ? [] : null);

            array_push($problems, ...($documented === null
                ? ["{$at}.{$name} is not documented"]
                : $this->compare($documented, $item, "{$at}.{$name}")));
        }

        return $problems;
    }

    /** @return non-empty-list<string> */
    private function typesOf(mixed $value): array
    {
        return match (true) {
            $value === null => ['null'],
            is_bool($value) => ['boolean'],
            is_int($value) => ['integer', 'number'],
            is_float($value) => ['number'],
            is_string($value) => ['string'],
            is_array($value) => ['array'],
            default => ['object'],
        };
    }
}
