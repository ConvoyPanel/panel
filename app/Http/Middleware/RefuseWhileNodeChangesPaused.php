<?php

namespace App\Http\Middleware;

use App\Exceptions\Http\Node\NodeChangesPausedException;
use App\Services\Nodes\NodeChangePause;
use App\Support\Api\Area;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * While {@see NodeChangePause} is on, people can sign in and look. Requests that change something
 * are refused before they write to the database, except the ones listed here: they change nothing on
 * a node, or are what the differences are settled with.
 *
 * A new route is refused until it's added.
 */
class RefuseWhileNodeChangesPaused
{
    /** Per API, `METHOD uri` with `*` for a parameter, or a prefix that ends in `/**`. */
    public const ALLOWED = [
        'client' => [
            'account/**',
            'telemetry/**',
            // Only a notice on the server's page.
            'DELETE servers/*/address-change',
        ],
        'admin' => [
            'node-changes/**',

            // Settling the differences.
            'POST servers/import/guests/*/*',
            // Takes servers out of the queue to move.
            'DELETE servers/migrations',
            // Says that a failed move was seen.
            'DELETE servers/*/migration/failure',
            'PATCH servers/*',
            'POST servers/*/confirm-guest',
            'POST servers/*/settings/unsuspend',

            // Getting a node to answer, or to be known at all.
            'POST clusters/*/unflag',
            'PUT nodes/*',
            'PATCH nodes/*',
            'DELETE nodes/*',
            'PATCH nodes/*/connectivity',
            'POST nodes/*/connectivity/retry',
            'POST nodes/*/test-connection',
            'POST nodes/*/agent/enrollment',
            'POST nodes/*/cluster-ca/approve',
            'PUT nodes/*/vmids',
            'POST nodes/*/network-interfaces',
            'POST nodes/*/addresses/resolve',
            'nodes/*/storages/**',

            // An import may need a pool that isn't there. Changing an address or a block that
            // servers use reaches their VMs.
            'POST address-block-groups',
            'PUT address-block-groups/*',
            'DELETE address-block-groups/*',
            'address-block-groups/*/nodes/**',
            'POST address-block-groups/*/address-blocks',
            'POST address-block-groups/*/address-blocks/*/addresses/generate',
            'POST address-block-groups/*/address-blocks/*/addresses/reserve',
            'DELETE address-block-groups/*/address-blocks/*/addresses/*/reserve',

            // Deleting an ISO deletes its copies on the nodes.
            'POST isos',
            'PUT|PATCH isos/*',
            'POST isos/query-remote-file',
            'isos/uploads/**',

            'admin-roles/**',
            'anchors/**',
            'backup-policies/**',
            'image-groups/**',
            'images/**',
            'overview/**',
            'provisioners/**',
            'relays/**',
            'server-presets/**',
            'settings/**',
            'tokens/**',
            'users/**',
            'version/**',
            'webhooks/**',
        ],
    ];

    public function __construct(private NodeChangePause $pause) {}

    public function handle(Request $request, Closure $next, string $api): Response
    {
        if (! $request->isMethodSafe() && ! $this->allows($request, $api) && $this->pause->isActive()) {
            throw new NodeChangesPausedException(isForAdmin: $api === 'admin');
        }

        return $next($request);
    }

    private function allows(Request $request, string $api): bool
    {
        [$methods, $uri] = self::describe($request->route()->methods(), $request->route()->uri());

        // Takes the server out of Convoy and leaves its VM alone.
        if ($api === 'admin' && "{$methods} {$uri}" === 'DELETE servers/*') {
            return $request->boolean('no_purge');
        }

        return self::isAllowed($api, $methods, $uri);
    }

    public static function isAllowed(string $api, string $methods, string $uri): bool
    {
        foreach (self::ALLOWED[$api] as $entry) {
            if (str_ends_with($entry, '/**')
                ? str_starts_with("{$uri}/", substr($entry, 0, -2))
                : $entry === "{$methods} {$uri}") {
                return true;
            }
        }

        return false;
    }

    /**
     * A route the way {@see self::ALLOWED} writes it.
     *
     * @param  list<string>  $methods
     * @return array{string, string}
     */
    public static function describe(array $methods, string $uri): array
    {
        return [
            implode('|', array_diff($methods, ['GET', 'HEAD', 'OPTIONS'])),
            (string) preg_replace('#\{[^}]+\}#', '*', Area::pathIn($uri)),
        ];
    }
}
