<?php

namespace App\Exceptions\Http\Api;

use App\Exceptions\HasErrorCode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Spatie\QueryBuilder\Exceptions\InvalidFilterQuery;
use Spatie\QueryBuilder\Exceptions\InvalidIncludeQuery;
use Spatie\QueryBuilder\Exceptions\InvalidQuery;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/** A request has a field or parameter the endpoint doesn't take. */
class UnknownParameterException extends UnprocessableEntityHttpException implements HasErrorCode
{
    /** @param  non-empty-array<string, string>  $errors  what's wrong with each, by its name in dot notation */
    private function __construct(string $message, public readonly array $errors)
    {
        parent::__construct($message);
    }

    /** @param  non-empty-list<string>  $names  in dot notation */
    public static function named(array $names): self
    {
        return new self(
            trans_choice(
                "{1} This endpoint doesn't take :names.|[2,*] This endpoint doesn't take these: :names.",
                count($names),
                ['names' => implode(', ', $names)],
            ),
            Arr::mapWithKeys($names, fn (string $name): array => [$name => __("This endpoint doesn't take :name.", ['name' => $name])]),
        );
    }

    /** A sort, filter or include the list doesn't have. The package's message names the ones it has. */
    public static function inQuery(InvalidQuery $e): self
    {
        $names = match (true) {
            $e instanceof InvalidFilterQuery => $e->unknownFilters->map(fn (string $name): string => "filter.{$name}")->values()->all(),
            $e instanceof InvalidIncludeQuery => ['include'],
            default => ['sort'],
        };

        return new self($e->getMessage(), array_fill_keys($names, $e->getMessage()));
    }

    public function errorCode(): string
    {
        return 'unknown_parameter';
    }

    /** Shaped like a validation error too, so a client finds the names where it looks for them. */
    public function render(Request $request): ?JsonResponse
    {
        if (! $request->expectsJson()) {
            return null;
        }

        return new JsonResponse([
            'message' => $this->getMessage(),
            'code' => $this->errorCode(),
            'errors' => array_map(fn (string $error): array => [$error], $this->errors),
        ], $this->getStatusCode());
    }
}
