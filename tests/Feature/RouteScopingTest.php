<?php

use Illuminate\Support\Facades\Route;

/*
 * Nested client routes rely on Laravel's scoped route-model binding, enabled
 * for the whole /api/client/v1 group in bootstrap/app.php, to keep a child
 * resource from being addressed through a parent that doesn't own it.
 *
 * That guarantee is structural rather than defensive: BackupController::restore()
 * and ::destroy() never compare $backup->server_id to $server->id, and neither
 * does the service layer beneath them. Moving a nested route out of the group,
 * or hanging ->withoutScopedBindings() off it, silently turns a 404 into a
 * cross-tenant read, restore or delete. These tests fail when that happens.
 */

/**
 * Nested routes that opt out of scoping on purpose.
 *
 * Short, and it should stay that way. Scoping a child through its parent is
 * cheap wherever the relationship exists, so an entry here has to say why it
 * doesn't. The ISO routes qualify: the library is panel-wide, so an ISO row
 * carries no node_id or server_id and there is no relationship for scoped
 * binding to resolve through. Every ISO is offerable on every node by design,
 * and what gates those two endpoints instead is the hidden flag, checked by
 * MediaRequest and covered in SettingsControllerTest.
 *
 * The backup policy routes qualify the same way: a policy is the admin's and
 * belongs to no server, so there is no relationship to scope through. What
 * keeps a client to the policies that reach them is the coverage check in
 * BackupPolicyOverrideController, covered in BackupScheduleApiTest. Firewall
 * policies are the same, checked in the client FirewallPolicyController and
 * covered in FirewallPolicyTest.
 *
 * Adding an entry means a child resource is once again addressable through a
 * parent that has no claim to it, so it should be a deliberate decision with
 * the reasoning written down, not a way to quiet a failing test.
 */
$deliberateOptOuts = [
    'api/client/v1/servers/{server}/settings/hardware/isos/{iso}/mount',
    'api/client/v1/servers/{server}/settings/hardware/isos/{iso}/unmount',
    'api/client/v1/servers/{server}/backup-policies/{backupPolicy}',
    'api/client/v1/servers/{server}/backup-policies/{backupPolicy}/reset',
    'api/client/v1/servers/{server}/firewall/policies/{firewallPolicy}',
];

it('scopes every nested client route to its parent', function () use ($deliberateOptOuts) {
    $nested = collect(Route::getRoutes()->getRoutes())
        ->filter(fn ($route): bool => str_starts_with($route->uri(), 'api/client/v1/'))
        ->filter(fn ($route): bool => count($route->parameterNames()) > 1);

    // Guards against the filters silently matching nothing and passing vacuously.
    expect($nested)->not->toBeEmpty();

    $unscoped = $nested
        ->reject(fn ($route) => $route->enforcesScopedBindings())
        ->map(fn ($route) => $route->uri())
        ->unique()
        ->sort()
        ->values()
        ->all();

    expect($unscoped)->toBe(collect($deliberateOptOuts)->sort()->values()->all());
});

it('resolves a backup through its server', function () {
    // The client, admin and application APIs each nest lock, restore and delete under the server.
    // The admin API's other backup delete, `backups/{backup}`, has no parent to scope to.
    $routes = collect(Route::getRoutes()->getRoutes())
        ->filter(fn ($route): bool => str_contains($route->uri(), 'servers/{server}/backups/{backup}'));

    expect($routes)->toHaveCount(9);

    $unscoped = $routes
        ->reject(fn ($route) => $route->enforcesScopedBindings())
        ->map(fn ($route): string => implode('|', $route->methods()).' '.$route->uri())
        ->values()
        ->all();

    expect($unscoped)->toBe([]);
});
