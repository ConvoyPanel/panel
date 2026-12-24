<?php

namespace App\Http\Middleware\Client\Server;

use App\Enums\Admin\AdminPermission;
use App\Enums\Server\ServerLifecycle;
use App\Exceptions\Http\RefusedException;
use App\Exceptions\Http\Server\ServerUnavailableException;
use App\Models\Server;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateServerAccess
{
    /**
     * Routes that this middleware should not apply to regardless of the server's condition.
     *
     * A server awaiting its first operating system is not ready, and its owner
     * picks one from the image list, so that list has to be here. Names, not
     * paths: renaming one of these routes without updating it here blocks the
     * route for every server that isn't ready.
     */
    public const EXCEPT = [
        'client.servers.show',
        'client.servers.show.deployment',
        'client.servers.show.retry-installation',
        'client.servers.image-groups.index',
        'client.servers.show.reinstall',
        'client.servers.show.reinstall-preview',
        'client.servers.show.reinstall-cancel',
    ];

    /** Open after a failed install too: a backup can be the way back to a working server. */
    public const EXCEPT_INSTALL_FAILED = [
        'client.servers.show.backups',
        'client.servers.show.backups.restore',
    ];

    /** A server that shuts down for a restore can be forced off. Starting it is refused. */
    public const EXCEPT_RESTORING = ['client.servers.show.power'];

    /**
     * Handle an incoming request.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $server = $request->route()->parameter('server');

        if (! $server instanceof Server) {
            throw RefusedException::notFound('server_not_found', __('Server not found'));
        }

        // 404 rather than 403 for all three misses: whether a server exists is itself something
        // only the people who can reach it should learn. The system actor behind an application
        // token isn't a user, even when its id matches the owner's.
        $reachable = $user instanceof User && (
            $user->id === $server->user_id
            || $server->subuserFor($user) !== null
            || $user->hasAdminPermission(AdminPermission::SERVERS_READ)
        );

        if (! $reachable) {
            throw RefusedException::notFound('server_not_found', __('Server not found'));
        }

        // Both axes, spelled out. Suspension used to be a lifecycle value, so `isReady()`
        // alone happened to cover it; now that they are separate columns, dropping either
        // check silently opens the API up to one of the two conditions.
        if (($server->isSuspended() || ! $server->isReady())
            && ! $request->routeIs(self::EXCEPT)
            && ! ($this->canRestore($server) && $request->routeIs(self::EXCEPT_INSTALL_FAILED))
            && ! ($this->isRestoring($server) && $request->routeIs(self::EXCEPT_RESTORING))) {
            throw new ServerUnavailableException($server);
        }

        return $next($request);
    }

    private function isRestoring(Server $server): bool
    {
        return $server->lifecycle === ServerLifecycle::RESTORING_BACKUP && ! $server->isSuspended();
    }

    private function canRestore(Server $server): bool
    {
        return $server->lifecycle === ServerLifecycle::INSTALL_FAILED && ! $server->isSuspended();
    }
}
