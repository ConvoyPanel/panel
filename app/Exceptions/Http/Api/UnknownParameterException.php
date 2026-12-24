<?php

namespace App\Exceptions\Http\Api;

use App\Exceptions\HasErrorCode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/** A request made with an API token has a field or parameter the endpoint doesn't take. */
class UnknownParameterException extends UnprocessableEntityHttpException implements HasErrorCode
{
    /** @param  non-empty-list<string>  $names  in dot notation */
    public function __construct(public readonly array $names)
    {
        parent::__construct(trans_choice(
            "{1} This endpoint doesn't take :names.|[2,*] This endpoint doesn't take these: :names.",
            count($names),
            ['names' => implode(', ', $names)],
        ));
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
            'errors' => Arr::mapWithKeys($this->names, fn (string $name) => [$name => [__("This endpoint doesn't take :name.", ['name' => $name])]]),
        ], $this->getStatusCode());
    }
}
