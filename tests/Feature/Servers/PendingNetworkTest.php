<?php

use App\Enums\Server\DeploymentStatus;
use App\Enums\Server\DeploymentType;
use App\Enums\Server\ServerLifecycle;
use App\Jobs\Server\SyncNetworkSettingsJob;
use App\Models\Deployment;
use App\Services\Servers\VmSyncService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/*
 * A server that moved, and whose VM still has the bridge and the address of the
 * node it left. Starting one is covered in PowerCommandTest, and the move that
 * leaves it like this in ServerMigrationAnchorTest.
 */
beforeEach(function (): void {
    [, , $this->server] = createServerModel();
    $this->deployment = $this->server->deployments()->create([
        'type' => DeploymentType::MIGRATE,
        'status' => DeploymentStatus::FAILED,
        'should_start_on_completion' => false,
        'requested_at' => now()->subYear(),
    ]);
    $this->server->update([
        'lifecycle' => ServerLifecycle::READY,
        'pending_network' => ['deployment_id' => $this->deployment->id, 'changes_addresses' => false, 'starts_on_boot' => true],
    ]);
    $this->path = "/api/admin/servers/{$this->server->uuid}";
    fakeProxmox([
        '*/firewall/ipset*' => Http::response(['data' => []]),
        '*/pending' => Http::response(['data' => []]),
    ]);

    $this->writes = fn (string $key) => collect(Http::recorded(fn (Request $request) => $request->method() === 'PUT' && isset($request[$key])))
        ->map(fn (array $pair) => $pair[0][$key])->values()->all();
});

it('stays suspended, because lifting that would start it', function (): void {
    $this->server->update(['suspended_at' => now(), 'is_started_on_unsuspend' => true]);

    $this->actingAs(admin())->postJson("{$this->path}/settings/unsuspend")
        ->assertConflict()->assertJsonPath('code', 'network_pending');

    expect($this->server->fresh())->isSuspended()->toBeTrue()->is_started_on_unsuspend->toBeTrue();
    Http::assertNotSent(fn (Request $request) => str_ends_with($request->url(), '/status/start'));

    // One that was off when it was suspended isn't started either way.
    $this->server->fresh()->update(['is_started_on_unsuspend' => false]);
    $this->postJson("{$this->path}/settings/unsuspend")->assertNoContent();
});

it('gets start on boot with its network, so that its node does not start it before', function (): void {
    $this->actingAs(admin())->getJson("{$this->path}/settings/hardware")->assertJsonPath('data.start_on_boot', true);
    $this->patchJson("{$this->path}/settings/hardware", ['start_on_boot' => false])->assertOk();
    expect($this->server->fresh())->pending_network->starts_on_boot->toBeFalse();

    $this->patchJson("{$this->path}/settings/hardware", ['start_on_boot' => true])->assertOk()
        ->assertJsonPath('data.start_on_boot', true);
    expect(($this->writes)('onboot'))->toBe([])
        ->and($this->server->fresh()->hardware_overrides)->toBe(['onboot' => 1]);

    app()->call([new SyncNetworkSettingsJob($this->server->fresh()), 'handle']);
    expect(($this->writes)('onboot'))->toBe([1]);
});

it('can start once its network is written in another way', function (Closure $write, array $onboot): void {
    $write($this->server->fresh());

    expect($this->server->fresh()->isNetworkPending())->toBeFalse()
        ->and(($this->writes)('onboot'))->toBe($onboot);
})->with([
    'its addresses are changed' => [fn ($server) => app()->call([new SyncNetworkSettingsJob($server), 'handle']), [1]],
    'its plan is changed' => [fn ($server) => app(VmSyncService::class)->handle($server), [1]],
    // The image or the backup says whether that one starts with its node.
    'it is rebuilt' => [fn ($server) => app(VmSyncService::class)->handle($server, freshGuest: true), []],
    'a backup is restored' => [function ($server): void {
        $server->update(['lifecycle' => ServerLifecycle::RESTORING_BACKUP]);
        app(VmSyncService::class)->handle($server);
    }, []],
]);

it('keeps the migration it can go on with, however old it is', function (): void {
    $this->artisan('maintenance:prune-deployments')->assertSuccessful();
    expect(Deployment::find($this->deployment->id))->not->toBeNull();

    $this->server->update(['pending_network' => null]);
    $this->artisan('maintenance:prune-deployments')->assertSuccessful();
    expect(Deployment::find($this->deployment->id))->toBeNull();
});
