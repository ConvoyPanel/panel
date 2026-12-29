<?php

use App\Enums\Server\ServerLifecycle;
use App\Enums\Server\SuspensionAction;
use App\Models\Server;
use App\Models\User;
use App\Services\Servers\ServerSuspensionService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

beforeEach(fn () => Cache::flush());

it('suspends without disturbing the lifecycle', function (): void {
    fakeProxmox();
    [$_owner, $_node, $server] = createServerModel();
    $server->update(['lifecycle' => ServerLifecycle::INSTALLING]);

    app(ServerSuspensionService::class)->toggle($server);

    // The whole point of the split: the stage the server was at survives the suspension,
    // where the old single-column scheme overwrote it and unsuspended back to `ready`.
    expect($server->fresh()->lifecycle)->toBe(ServerLifecycle::INSTALLING)
        ->and($server->fresh()->isSuspended())->toBeTrue();
});

it('unsuspends without disturbing the lifecycle', function (): void {
    fakeProxmox();
    [$_owner, $_node, $server] = createServerModel();
    $server->update([
        'lifecycle' => ServerLifecycle::INSTALL_FAILED,
        'suspended_at' => now(),
    ]);

    app(ServerSuspensionService::class)->toggle($server, SuspensionAction::UNSUSPEND);

    expect($server->fresh()->lifecycle)->toBe(ServerLifecycle::INSTALL_FAILED)
        ->and($server->fresh()->isSuspended())->toBeFalse();
});

it('restores the original suspension time when unsuspending fails', function (): void {
    Http::fake(['*' => Http::response(['errors' => ['boom']], 500)]);
    [$_owner, $_node, $server] = createServerModel();
    $suspendedAt = now()->subDays(3)->startOfSecond();
    $server->refresh()->update(['suspended_at' => $suspendedAt]);

    expect(fn () => app(ServerSuspensionService::class)->toggle($server, SuspensionAction::UNSUSPEND))
        ->toThrow(Exception::class);

    // Rolled back to the time it was actually suspended, not to "now".
    expect($server->fresh()->suspended_at->equalTo($suspendedAt))->toBeTrue();
});

it('blocks client API access to a suspended server that is otherwise ready', function (): void {
    [$owner, $_node, $server] = createServerModel();
    $server->update([
        'lifecycle' => ServerLifecycle::READY,
        'suspended_at' => now(),
    ]);

    // `isReady()` is true here. Before the split, suspension lived in the same column and
    // made it false; now the gate has to check both axes or this request sails through.
    $this->actingAs($owner)
        ->getJson("/api/client/v1/servers/{$server->uuid}/backups")
        ->assertConflict();
});

it('blocks reinstalling a suspended server', function (): void {
    [$owner, $_node, $server] = createServerModel();
    $server->update([
        'lifecycle' => ServerLifecycle::READY,
        'suspended_at' => now(),
    ]);

    // Exempt from the access middleware, so its own authorize() carries the check.
    $this->actingAs($owner)
        ->postJson("/api/client/v1/servers/{$server->uuid}/settings/reinstall", [])
        ->assertConflict()
        ->assertJsonPath('code', 'server_suspended');
});

it('blocks retrying installation on a suspended server', function (): void {
    [$owner, $_node, $server] = createServerModel();
    $server->update([
        'lifecycle' => ServerLifecycle::INSTALL_FAILED,
        'suspended_at' => now(),
    ]);

    $this->actingAs($owner)
        ->postJson("/api/client/v1/servers/{$server->uuid}/retry-installation")
        ->assertConflict()
        ->assertJsonPath('code', 'server_suspended');

    expect($server->fresh()->lifecycle)->toBe(ServerLifecycle::INSTALL_FAILED);
});

it('exposes lifecycle and suspension as separate fields', function (): void {
    [$_owner, $_node, $server] = createServerModel();
    $admin = User::factory()->create(['is_root_admin' => true]);
    $server->update([
        'lifecycle' => ServerLifecycle::READY,
        'suspended_at' => now(),
    ]);

    $this->actingAs($admin)
        ->getJson("/api/admin/servers/{$server->uuid}")
        ->assertOk()
        ->assertJsonPath('data.lifecycle', ServerLifecycle::READY->value)
        ->assertJsonPath('data.suspended_at', fn ($value) => $value !== null);
});

it('counts a suspended ready server as suspended rather than ready', function (): void {
    $admin = User::factory()->create(['is_root_admin' => true]);
    [$_owner, $node, $server] = createServerModel();
    $server->update([
        'lifecycle' => ServerLifecycle::READY,
        'suspended_at' => now(),
    ]);
    Server::factory()->for($node)->for($admin)->create(['lifecycle' => ServerLifecycle::READY]);

    // Two ready servers, one of which is also suspended. The suspended one is carved out of
    // the ready count.
    $this->actingAs($admin)
        ->getJson('/api/admin/overview')
        ->assertOk()
        ->assertJsonPath('data.servers.total', 2)
        ->assertJsonPath('data.servers.ready', 1)
        ->assertJsonPath('data.servers.suspended', 1);
});
