<?php

use App\Enums\Admin\AdminPermission;
use App\Support\Admin\AdminPermissions;
use App\Support\Api\TokenAbilities;
use Illuminate\Http\Request;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/**
 * Every admin route has to resolve to a permission in the catalog.
 *
 * {@see AdminPermissions::requiredFor()} answers `null` for a path it does not recognize, which
 * only a superadmin satisfies. That is the right default -- a new route is closed rather than
 * open -- but it is also silent, so a group added without being classified would quietly be
 * unreachable for every narrower role. This is what makes that a failing build instead.
 */
it('resolves every admin route to a catalog permission', function (): void {
    $unclassified = collect(Route::getRoutes()->getRoutes())
        ->filter(fn (RoutingRoute $route) => Str::startsWith($route->uri(), 'api/admin/'))
        ->reject(fn (RoutingRoute $route) => AdminPermissions::requiredFor(
            Request::create('/'.$route->uri(), collect($route->methods())->first(
                fn (string $method) => $method !== 'HEAD',
            )),
        ) !== null)
        ->map(fn (RoutingRoute $route) => $route->uri())
        ->unique()
        ->values()
        ->all();

    expect($unclassified)->toBe([]);
});

it('derives the action from the method', function (): void {
    $required = fn (string $method, string $uri) => AdminPermissions::requiredFor(
        Request::create("/api/admin/{$uri}", $method),
    )?->value;

    expect($required('GET', 'isos'))->toBe('isos.read')
        ->and($required('POST', 'isos'))->toBe('isos.manage')
        ->and($required('PUT', 'isos/1'))->toBe('isos.manage')
        ->and($required('DELETE', 'isos/1'))->toBe('isos.manage');
});

it('carves out the two permissions that are not their resource', function (): void {
    $required = fn (string $method, string $uri) => AdminPermissions::requiredFor(
        Request::create("/api/admin/{$uri}", $method),
    )?->value;

    expect($required('POST', 'servers/12/power'))->toBe('servers.power')
        ->and($required('POST', 'users/12/generate-sso-token'))->toBe('users.impersonate')
        // The neighboring routes are unaffected.
        ->and($required('POST', 'servers/12/settings/suspend'))->toBe('servers.manage')
        ->and($required('POST', 'users/12/invite'))->toBe('users.manage');
});

it('resolves the same permission under both prefixes', function (): void {
    // The admin panel and the Application API share one route file; a permission that depended on
    // which prefix the request arrived under would be a hole in exactly one of them.
    expect(AdminPermissions::requiredFor(Request::create('/api/application/v1/nodes', 'GET')))
        ->toBe(AdminPermissions::requiredFor(Request::create('/api/admin/nodes', 'GET')));
});

it('requires an unrestricted role for a path outside the catalog', function (): void {
    expect(AdminPermissions::requiredFor(Request::create('/api/admin/something-new', 'GET')))
        ->toBeNull();
});

it('reads a token as holding a permission when it covers every segment the permission governs', function (): void {
    $holds = fn (array $abilities, AdminPermission $permission) => AdminPermissions::grantedByToken($abilities, $permission);

    expect(AdminPermissions::segmentsFor(AdminPermission::NODES_MANAGE))->toEqualCanonicalizing(['nodes', 'storages', 'clusters'])
        ->and(AdminPermissions::segmentsFor(AdminPermission::OVERVIEW_READ))->toEqualCanonicalizing(['overview', 'version'])
        ->and(AdminPermissions::segmentsFor(AdminPermission::USERS_IMPERSONATE))->toBe(['users'])
        ->and($holds(['nodes:write'], AdminPermission::NODES_MANAGE))->toBeFalse()
        ->and($holds(['nodes:write', 'storages:write', 'clusters:*'], AdminPermission::NODES_MANAGE))->toBeTrue()
        // `write` covers `read`, as `manage` does.
        ->and($holds(['nodes:write', 'storages:write', 'clusters:write'], AdminPermission::NODES_READ))->toBeTrue()
        ->and($holds(['nodes:read', 'storages:read', 'clusters:read'], AdminPermission::NODES_MANAGE))->toBeFalse()
        // The carve-outs are writes on the segment their route sits under.
        ->and($holds(['servers:write'], AdminPermission::SERVERS_POWER))->toBeTrue()
        ->and($holds(['servers:read'], AdminPermission::SERVERS_POWER))->toBeFalse()
        ->and($holds(['users:write'], AdminPermission::USERS_IMPERSONATE))->toBeTrue()
        // No token reaches /tokens, so no scoped token holds what governs it.
        ->and($holds(array_map(fn (string $r) => "{$r}:*", TokenAbilities::RESOURCES), AdminPermission::TOKENS_MANAGE))->toBeFalse()
        ->and($holds(['*'], AdminPermission::TOKENS_MANAGE))->toBeTrue();
});
