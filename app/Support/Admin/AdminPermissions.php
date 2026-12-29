<?php

namespace App\Support\Admin;

use App\Enums\Admin\AdminPermission;
use App\Exceptions\Http\RefusedException;
use App\Models\PersonalAccessToken;
use App\Models\SystemActor;
use App\Models\User;
use App\Support\Api\Area;
use App\Support\Api\ScopedTokenAbilities;
use App\Support\Api\TokenAbilities;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Derives the admin permission a request requires, the way
 * {@see ScopedTokenAbilities::requiredFor()} derives a token ability.
 *
 * The resource is the first path segment under the admin prefix, read through
 * {@see self::RESOURCES} so that sibling groups fold into the thing they belong to -- storages
 * and clusters are part of administering nodes, presets and stray backups part of administering
 * servers. The action is `read` for GET/HEAD and `manage` for everything else.
 *
 * A segment with no entry resolves to `null`, which only a superadmin satisfies. A route added
 * without a catalog entry is therefore closed rather than open, and
 * `RouteAdminPermissionCoverageTest` fails until it is classified.
 */
final class AdminPermissions
{
    /** Path segment => the permission resource that governs it. */
    private const RESOURCES = [
        'overview' => 'overview',
        // What the panel is running and whether a newer release exists. It sits on the dashboard,
        // and `POST /version/check` is a refresh rather than a change, so both fold into
        // `overview.read` -- see the fallback in self::requiredFor().
        'version' => 'overview',
        'audit-logs' => 'audit-logs',
        'nodes' => 'nodes',
        'storages' => 'nodes',
        'clusters' => 'nodes',
        'servers' => 'servers',
        // The pause after a restore, and what it's for: comparing the servers.
        'node-changes' => 'servers',
        'server-presets' => 'servers',
        'backups' => 'servers',
        // A policy decides what happens to servers, on every node it covers.
        'backup-policies' => 'servers',
        'firewall-policies' => 'servers',
        'address-block-groups' => 'address-block-groups',
        'images' => 'image-groups',
        'image-groups' => 'image-groups',
        // A provisioner is part of an image: it runs on what the image builds.
        'provisioners' => 'image-groups',
        'isos' => 'isos',
        'users' => 'users',
        'admin-roles' => 'users',
        'anchors' => 'anchors',
        'relays' => 'anchors',
        'settings' => 'settings',
        // A webhook hears every audit entry it subscribes to, so it is panel configuration.
        'webhooks' => 'settings',
        // No `tokens.read`: listing panel-wide API tokens is part of managing them, and the
        // fallback below picks `tokens.manage` for the GET as well.
        'tokens' => 'tokens',
    ];

    /**
     * Routes whose permission is not the one their resource and method imply.
     *
     * Keyed `METHOD path`, with `*` standing in for a bound parameter. Both entries exist because
     * the operator who needs them is not the operator who should hold `manage`.
     *
     * @var array<string, AdminPermission>
     */
    private const OVERRIDES = [
        'POST servers/*/power' => AdminPermission::SERVERS_POWER,
        'POST users/*/generate-sso-token' => AdminPermission::USERS_IMPERSONATE,
    ];

    /** Segments no token reaches (`DenyApiTokenAccess`), so a token can't lack an ability for them. */
    private const SESSION_ONLY = ['node-changes'];

    /**
     * The permission this request requires, or null when nothing in the catalog covers it.
     */
    public static function requiredFor(Request $request): ?AdminPermission
    {
        $path = Area::pathIn($request->path());

        if ($override = self::override($request->method(), $path)) {
            return $override;
        }

        $resource = self::RESOURCES[Str::before($path, '/')] ?? null;

        if ($resource === null) {
            return null;
        }

        return self::resolve($resource, in_array($request->method(), ['GET', 'HEAD'], true) ? 'read' : 'manage');
    }

    /**
     * The first path segments `$permission` governs, the inverse of {@see self::requiredFor()}:
     * every segment whose reads or writes require it, and the segment of each override that
     * names it.
     *
     * @return list<string>
     */
    public static function segmentsFor(AdminPermission $permission): array
    {
        $segments = array_keys(array_filter(
            self::RESOURCES,
            fn (string $resource): bool => in_array($permission, [self::resolve($resource, 'read'), self::resolve($resource, 'manage')], true),
        ));

        foreach (self::OVERRIDES as $pattern => $overridden) {
            if ($overridden === $permission) {
                $segments[] = Str::of($pattern)->after(' ')->before('/')->toString();
            }
        }

        return array_values(array_unique($segments));
    }

    /**
     * Whether a token with `$abilities` reaches everything `$permission` does.
     *
     * The token needs the ability for every segment the permission governs: `read` for a `read`
     * permission and `write` for any other. `write` implying `read` then gives `manage` covering
     * `read`, as it does for a role. A segment outside {@see TokenAbilities::RESOURCES} takes `*`,
     * as a request to it does, so no scoped token holds `tokens.manage`.
     *
     * @param  list<string>  $abilities
     */
    public static function grantedByToken(array $abilities, AdminPermission $permission): bool
    {
        $segments = array_diff(self::segmentsFor($permission), self::SESSION_ONLY);
        $action = str_ends_with($permission->value, '.read') ? 'read' : 'write';

        foreach ($segments as $segment) {
            $required = in_array($segment, TokenAbilities::RESOURCES, true) ? "{$segment}:{$action}" : '*';

            if (! TokenAbilities::grants($abilities, $required)) {
                return false;
            }
        }

        // A permission no route requires is checked somewhere this can't see.
        return $segments !== [];
    }

    /**
     * Whether the caller holds `$permission`, for what a request does or shows beyond the resource
     * it is on.
     *
     * The panel owns the application tokens and may do anything, so a token also has to have the
     * ability itself, for the permission's own resource.
     */
    public static function heldBy(Request $request, AdminPermission $permission): bool
    {
        /** @var User|SystemActor|null $actor */
        $actor = $request->user();

        return $actor !== null && self::tokenAllows($request, $permission) && $actor->hasAdminPermission($permission);
    }

    /** Refuses a request whose caller doesn't hold `$permission`, the way the middleware does. */
    public static function require(Request $request, AdminPermission $permission): void
    {
        if (! self::tokenAllows($request, $permission)) {
            throw RefusedException::forbidden('token_ability_missing', __('This token is missing the required ability: :required.', ['required' => self::abilityFor($permission)]));
        }

        if (! self::heldBy($request, $permission)) {
            throw RefusedException::forbidden('permission_missing', __('Your role is missing the required permission: :required.', ['required' => $permission->value]));
        }
    }

    /** Whether the request's token has the ability, if it came with one. */
    private static function tokenAllows(Request $request, AdminPermission $permission): bool
    {
        $token = $request->user()?->currentAccessToken();

        return ! $token instanceof PersonalAccessToken
            || TokenAbilities::grants($token->abilities ?? [], self::abilityFor($permission));
    }

    private static function abilityFor(AdminPermission $permission): string
    {
        $resource = Str::before($permission->value, '.');

        return $resource.(Str::endsWith($permission->value, '.read') ? ':read' : ':write');
    }

    /**
     * A resource that has only one of the two actions answers for both: `tokens` has no read, and
     * `overview` no manage.
     */
    private static function resolve(string $resource, string $action): ?AdminPermission
    {
        return AdminPermission::tryFrom("{$resource}.{$action}")
            ?? AdminPermission::tryFrom("{$resource}.manage")
            ?? AdminPermission::tryFrom("{$resource}.read");
    }

    private static function override(string $method, string $path): ?AdminPermission
    {
        foreach (self::OVERRIDES as $pattern => $permission) {
            [$patternMethod, $patternPath] = explode(' ', $pattern, 2);

            if ($method === $patternMethod && Str::is($patternPath, $path)) {
                return $permission;
            }
        }

        return null;
    }
}
