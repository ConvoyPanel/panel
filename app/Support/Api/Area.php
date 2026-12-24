<?php

namespace App\Support\Api;

use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * The panel's APIs, by the start of their paths.
 *
 * The two that programs call have a version there. The panel's pages use the client API too, and
 * `/api/admin` for the rest, which has the routes of the application API and no version: only the
 * panel it came with calls it.
 */
enum Area: string
{
    case ADMIN = 'api/admin';
    case APPLICATION = 'api/application/v1';
    case CLIENT = 'api/client/v1';

    public static function of(Request $request): ?self
    {
        foreach (self::cases() as $area) {
            if ($request->is($area->value, "{$area->value}/*")) {
                return $area;
            }
        }

        return null;
    }

    /** A path or a route's URI without the area it's in: `servers/7/power`. */
    public static function pathIn(string $path): string
    {
        foreach (self::cases() as $area) {
            if (Str::startsWith("{$path}/", "{$area->value}/")) {
                return trim(Str::after($path, $area->value), '/');
            }
        }

        return trim($path, '/');
    }

    /** Where `$path` is now, for an address from before the version was part of it. */
    public static function withVersion(string $path): ?string
    {
        if (preg_match('#^api/(application|client)(?:/(?!v\d+(?:/|$))(.*))?$#', $path, $match) !== 1) {
            return null;
        }

        $area = $match[1] === 'client' ? self::CLIENT : self::APPLICATION;

        return rtrim("/{$area->value}/".($match[2] ?? ''), '/');
    }
}
