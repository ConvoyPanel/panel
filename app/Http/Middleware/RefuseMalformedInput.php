<?php

namespace App\Http\Middleware;

use App\Exceptions\Http\Api\MalformedRequestException;
use App\Support\Api\Area;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Turns away an API request whose body can't be read, before validation reports every field in it
 * as missing.
 *
 * Also one with a NUL byte in a value. Postgres can't store one, and a value that gets past it
 * ends there on its way to Proxmox.
 */
class RefuseMalformedInput
{
    /** The APIs for programs. The pages of the panel that only it uses take forms as well. */
    private const JSON_ONLY = [Area::APPLICATION, Area::CLIENT];

    /** A file in chunks, and a profile picture. */
    private const UPLOADS = ['api/*/uploads/*', 'api/*/account/avatar'];

    /** What people send by accident to the others. */
    private const UNREADABLE = ['text/plain', 'text/xml', 'application/xml'];

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->is('api/*')) {
            $this->checkBody($request);
            $this->checkValues($request);
        }

        return $next($request);
    }

    private function checkBody(Request $request): void
    {
        $type = strtolower(trim(explode(';', (string) $request->headers->get('Content-Type'))[0]));

        // Neither is read for any other type: an upload's body is large.
        if ($request->isJson() && ($content = $request->getContent()) !== '') {
            json_decode($content);

            if (json_last_error() !== JSON_ERROR_NONE) {
                throw MalformedRequestException::invalidJson(json_last_error_msg());
            }
        } elseif ($this->isRefused($request, $type) && $this->hasBody($request)) {
            throw MalformedRequestException::unsupportedType($type);
        }
    }

    private function isRefused(Request $request, string $type): bool
    {
        return in_array($type, self::UNREADABLE, true)
            || (in_array(Area::of($request), self::JSON_ONLY, true) && ! $request->is(...self::UPLOADS));
    }

    /** PHP takes a multipart body apart itself, and leaves nothing of it to read. */
    private function hasBody(Request $request): bool
    {
        return $request->request->count() > 0
            || $request->files->count() > 0
            || (int) $request->headers->get('Content-Length') > 0
            || $request->getContent() !== '';
    }

    private function checkValues(Request $request): void
    {
        $values = Arr::dot($request->all());
        $refused = array_keys(array_filter($values, fn (mixed $value): bool => is_string($value) && str_contains($value, "\0")));

        if ($refused !== []) {
            throw ValidationException::withMessages(array_fill_keys(
                $refused,
                __("This can't contain a NUL character."),
            ));
        }
    }
}
