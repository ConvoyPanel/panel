<?php

namespace App\Http\Middleware;

use App\Support\Api\TokenRequest;
use App\Support\Api\UnknownFields;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use ReflectionNamedType;
use ReflectionParameter;
use Spatie\LaravelData\Data;
use Symfony\Component\HttpFoundation\Response;

/**
 * Refuses fields sent to a write that takes none, such as a `reason` for lifting a suspension.
 *
 * {@see UnknownFields} looks after the ones that have a form request. Like that, only for API tokens.
 */
class RefuseUnreadFields
{
    public function __construct(private UnknownFields $fields) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->isMethodSafe() && TokenRequest::is($request) && ! self::readsFields($request->route())) {
            $this->fields->refuseAll($request);
        }

        return $next($request);
    }

    /** Whether the controller is given the request in any form. */
    public static function readsFields(Route $route): bool
    {
        return collect($route->signatureParameters())->contains(function (ReflectionParameter $parameter) {
            $type = $parameter->getType();

            return $type instanceof ReflectionNamedType
                && (is_a($type->getName(), Request::class, true) || is_a($type->getName(), Data::class, true));
        });
    }
}
