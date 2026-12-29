<?php

namespace App\Http\Middleware;

use App\Exceptions\Http\Api\UnknownParameterException;
use App\Support\Api\QueryBuilder;
use App\Support\Api\TokenRequest;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Refuses a filter or sort that the endpoint never looked at.
 *
 * {@see QueryBuilder} checks them for the lists that have any. The others, such as a server's disks,
 * would return everything as if the filter had matched it all. What reads them is only known once
 * the answer is there, and a GET that is thrown away has changed nothing.
 *
 * Only for API tokens: a bookmark in the panel can carry one that's gone.
 */
class RefuseIgnoredListParameters
{
    private const CHECKED = 'list_parameters_checked';

    /** Called by whatever refuses the ones it doesn't know itself. */
    public static function markChecked(Request $request): void
    {
        $request->attributes->set(self::CHECKED, true);
    }

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if ($request->isMethodSafe()
            && $response->isSuccessful()
            && ! $request->attributes->has(self::CHECKED)
            && TokenRequest::is($request)
            && ($ignored = $this->sent($request)) !== []) {
            throw UnknownParameterException::named($ignored);
        }

        return $response;
    }

    /** @return list<string> in dot notation */
    private function sent(Request $request): array
    {
        $filter = $request->query->all()['filter'] ?? null;

        return [
            ...(is_array($filter)
                ? array_map(fn (string|int $name): string => "filter.{$name}", array_keys($filter))
                : ($request->query->has('filter') ? ['filter'] : [])),
            ...array_values(array_filter(['sort', 'include'], fn (string $name) => $request->query->has($name))),
        ];
    }
}
