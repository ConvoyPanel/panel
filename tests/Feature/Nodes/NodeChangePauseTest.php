<?php

use App\Enums\Admin\AdminPermission;
use App\Enums\Audit\AuditEvent;
use App\Enums\Node\NodeStatus;
use App\Enums\Server\DeploymentStatus;
use App\Enums\Server\DeploymentType;
use App\Enums\Server\MigrationDisposition;
use App\Enums\Server\ProgressMode;
use App\Enums\Server\ServerFlagReason;
use App\Enums\Server\ServerLifecycle;
use App\Exceptions\Http\Node\NodeChangesPausedException;
use App\Http\Middleware\RefuseWhileNodeChangesPaused;
use App\Jobs\Node\CompareNodeGuestsJob;
use App\Jobs\Node\PollNodeStatusJob;
use App\Jobs\Node\ReconcileFirewallPoliciesJob;
use App\Jobs\Node\ReconcileNodeAccessJob;
use App\Jobs\Node\SyncPortForwardsJob;
use App\Jobs\Server\ApplyRestoredSettingsJob;
use App\Jobs\Server\CheckPendingChangesJob;
use App\Jobs\Server\FindRestoreTaskJob;
use App\Jobs\Server\FinishGuestImportJob;
use App\Jobs\Server\MonitorBackupRestorationJob;
use App\Jobs\Server\ShutDownForRestoreJob;
use App\Jobs\Server\SyncServerFirewallPoliciesJob;
use App\Jobs\Server\SyncServerProxmoxTagsJob;
use App\Jobs\Server\SyncServerRateLimitJob;
use App\Models\AuditLog;
use App\Models\Deployment;
use App\Models\NetworkInterface;
use App\Models\Node;
use App\Models\Server;
use App\Models\ServerMigrationTransfer;
use App\Models\UnmanagedGuest;
use App\Services\Anchor\GuestNetworkSettings;
use App\Services\Nodes\GuestStateCache;
use App\Services\Nodes\NodeChangePause;
use App\Services\Nodes\NodeComparisonService;
use App\Services\Nodes\NodeStatusPollService;
use App\Services\Servers\ServerSuspensionService;
use App\Support\Jobs\JobQueue;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;

beforeEach(function () {
    Cache::flush();
    [$this->owner, $this->node, $this->server] = createServerModel();
    $this->server->refresh();
    $this->pause = app(NodeChangePause::class);
    $this->pause->begin(CarbonImmutable::parse('2026-12-23T07:44:00Z'));
});

/** Requests that aren't a GET, as `METHOD path`. */
function changesSent(): array
{
    return Http::recorded(fn (Request $request): bool => $request->method() !== 'GET')
        ->map(fn (array $pair): string => $pair[0]->method().' '.parse_url($pair[0]->url(), PHP_URL_PATH))
        ->values()
        ->all();
}

function guestStatus(string $status): array
{
    return ['*/status/current' => Http::response(['data' => [
        'status' => $status, 'uptime' => 0, 'cpu' => 0, 'maxmem' => 1024, 'mem' => 0,
    ]])];
}

it('reads the row that `convoy restore` writes', function () {
    DB::table('settings')->where('name', NodeChangePause::NAME)->delete();
    DB::insert(<<<'SQL'
        INSERT INTO settings ("group", name, locked, payload, created_at, updated_at)
        VALUES ('install', 'node_changes_paused', false, '{"since": "2026-12-24T08:00:00Z", "backup_made_at": "2026-12-23T07:44:00Z"}', now(), now())
        SQL);
    app()->forgetScopedInstances();

    $pause = app(NodeChangePause::class);

    expect($pause->isActive())->toBeTrue()
        ->and($pause->since()?->toIso8601ZuluString())->toBe('2026-12-24T08:00:00Z')
        ->and($pause->backupMadeAt()?->toIso8601ZuluString())->toBe('2026-12-23T07:44:00Z');
});

it('can be turned on by hand, for a database that `convoy restore` has nothing to do with', function () {
    $this->pause->end();

    $this->artisan('nodes:pause-changes', ['--backup-time' => 'yesterday-ish'])->assertFailed();
    expect($this->pause->isActive())->toBeFalse();

    $this->artisan('nodes:pause-changes', ['--backup-time' => '2026-12-23T07:44:00Z'])->assertSuccessful();
    expect($this->pause->backupMadeAt()?->toIso8601ZuluString())->toBe('2026-12-23T07:44:00Z');
});

it('refuses every call to a node that changes something, and lets the others through', function () {
    Http::fake();
    $client = fn () => $this->node->anchorHttp();

    foreach (['post', 'put', 'delete', 'patch'] as $method) {
        expect(fn () => $client()->{$method}('https://node.example.com/api2/json/nodes/pve/qemu/100/status/start'))
            ->toThrow(NodeChangesPausedException::class);
    }
    Http::assertNothingSent();

    $client()->get('https://node.example.com/api2/json/cluster/resources');
    $client()->post('https://node.example.com/api/v1/panel/check-in');
    $client()->post('https://node.example.com/api/v1/console/close');
    $client()->post('https://node.example.com/api2/json/nodes/pve/qemu/100/agent/ping');
    Http::assertSentCount(4);

    $this->pause->end();
    $client()->post('https://node.example.com/api2/json/nodes/pve/qemu/100/status/start');
    Http::assertSentCount(5);
});

it('lets customers look but not change their servers', function () {
    fakeProxmox();

    $this->actingAs($this->owner)
        ->postJson("/api/client/v1/servers/{$this->server->uuid}/power", ['command' => 'start'])
        ->assertConflict()
        ->assertJsonPath('code', 'node_changes_paused')
        ->assertJsonPath('message', 'Changes to servers are paused right now. Try again later.');
    $this->postJson("/api/client/v1/servers/{$this->server->uuid}/create-console-session", ['type' => 'novnc'])->assertConflict();

    $this->getJson("/api/client/v1/servers/{$this->server->uuid}")->assertOk();
    $this->patchJson('/api/client/v1/account/locale', ['locale' => 'de'])->assertSuccessful();

    expect(changesSent())->toBe([]);
});

it('refuses what an admin or a program would change on a node, before anything is written', function () {
    fakeProxmox();
    $this->actingAs(admin());

    $this->deleteJson("/api/admin/servers/{$this->server->uuid}")
        ->assertConflict()
        ->assertJsonPath('code', 'node_changes_paused');
    $this->postJson("/api/admin/servers/{$this->server->uuid}/settings/suspend")->assertConflict();

    expect($this->server->fresh())->lifecycle->toBe(ServerLifecycle::READY)->suspended_at->toBeNull();

    $this->postJson('/api/admin/server-presets', [])->assertUnprocessable();
});

it('takes a server out of Convoy without touching its VM', function () {
    fakeProxmox();

    $this->actingAs(admin())
        ->deleteJson("/api/admin/servers/{$this->server->uuid}", ['no_purge' => true])
        ->assertNoContent();

    expect(Server::query()->find($this->server->id))->toBeNull()
        ->and(changesSent())->toBe([]);
});

it('allows only routes that exist, and nothing else that changes something', function () {
    $routes = collect(Route::getRoutes()->getRoutes())
        ->map(fn (RoutingRoute $route): ?array => preg_match('#^api/(client|admin)/#', $route->uri(), $matches) === 1
            ? [$matches[1], ...RefuseWhileNodeChangesPaused::describe($route->methods(), $route->uri())]
            : null)
        ->filter(fn (?array $route): bool => $route !== null && $route[1] !== '');

    foreach (RefuseWhileNodeChangesPaused::ALLOWED as $api => $entries) {
        foreach ($entries as $entry) {
            $isUsed = $routes->contains(fn (array $route): bool => $route[0] === $api && (str_ends_with($entry, '/**')
                ? str_starts_with("{$route[2]}/", substr($entry, 0, -2))
                : $entry === "{$route[1]} {$route[2]}"));

            expect($isUsed)->toBeTrue("No route matches \"{$entry}\" anymore.");
        }
    }

    // Everything that names a server, except what the differences are settled with.
    $open = $routes
        ->filter(fn (array $route): bool => str_starts_with($route[2], 'servers') && RefuseWhileNodeChangesPaused::isAllowed(...$route))
        ->map(fn (array $route): string => "{$route[1]} {$route[2]}")
        ->values()
        ->all();

    expect($open)->toEqualCanonicalizing([
        'DELETE servers/migrations',
        'DELETE servers/*/address-change',
        'DELETE servers/*/migration/failure',
        'POST servers/import/guests/*/*',
        'PATCH servers/*',
        'POST servers/*/confirm-guest',
        'POST servers/*/settings/unsuspend',
    ]);
});

it('skips the scheduled commands that change nodes, and runs the ones that look', function () {
    $skipped = collect(app(Schedule::class)->events())
        ->reject(fn ($event): bool => $event->command === null || $event->filtersPass(app()))
        ->map(fn ($event): ?string => preg_replace("/^.*artisan'? /", '', (string) $event->command))
        ->values()
        ->all();

    expect($skipped)->toEqualCanonicalizing([
        'maintenance:prune-deployments',
        'maintenance:undo-lost-migrations',
        'maintenance:resume-lost-backups',
        'maintenance:resume-lost-restores',
        'maintenance:prune-backups',
        'backups:run-schedules',
        'nodes:catch-up',
        'nodes:sync-port-forwards',
        'servers:sweep-provisioning-runs',
        'servers:sync-rate-limits',
    ]);
});

it('ends the jobs that bring a node up to date without calling it', function (string $job, string $id) {
    Http::fake();

    $job::dispatchSync($this->server->{$id});

    Http::assertNothingSent();
})->with([
    [SyncPortForwardsJob::class, 'node_id'],
    [ReconcileFirewallPoliciesJob::class, 'node_id'],
    [ReconcileNodeAccessJob::class, 'node_id'],
    [SyncServerFirewallPoliciesJob::class, 'id'],
    [SyncServerProxmoxTagsJob::class, 'id'],
]);

it('does the same for the jobs that take a server', function (string $job) {
    Http::fake();

    $job::dispatchSync($this->server);

    Http::assertNothingSent();
})->with([SyncServerRateLimitJob::class, CheckPendingChangesJob::class]);

it('leaves an unfinished restore as it is, which is taken on again after the pause', function (Closure $job) {
    Http::fake();
    $this->server->update(['lifecycle' => ServerLifecycle::RESTORING_BACKUP]);
    $deployment = $this->server->deployments()->create([
        'type' => DeploymentType::RESTORE,
        'status' => DeploymentStatus::RUNNING,
        'should_start_on_completion' => true,
        'context' => ['restore' => [], 'restore_requested_at' => now()->subDay()->getTimestamp()],
        'requested_at' => now()->subDay(),
        'started_at' => now()->subDay(),
    ]);
    $deployment->addSteps(array_map(
        fn (string $name): array => ['name' => $name, 'status' => DeploymentStatus::PENDING, 'progress_mode' => ProgressMode::INDETERMINATE],
        ['shut-down-vm', 'restore-backup', 'apply-settings', 'start-vm'],
    ));

    dispatch_sync($job($deployment->fresh('steps')));

    Http::assertNothingSent();
    expect($this->server->fresh()->lifecycle)->toBe(ServerLifecycle::RESTORING_BACKUP)
        ->and($deployment->fresh()->status)->toBe(DeploymentStatus::RUNNING);
})->with([
    'shutting down' => [fn (Deployment $deployment): ShutDownForRestoreJob => new ShutDownForRestoreJob($deployment->steps[0])],
    'looking for it' => [fn (Deployment $deployment): FindRestoreTaskJob => new FindRestoreTaskJob($deployment->steps[1])],
    'restoring' => [fn (Deployment $deployment): MonitorBackupRestorationJob => new MonitorBackupRestorationJob($deployment->server, 'UPID:restore')],
    'applying the settings' => [fn (Deployment $deployment): ApplyRestoredSettingsJob => new ApplyRestoredSettingsJob($deployment)],
]);

it("doesn't stop a suspended server that runs until the pause ends", function () {
    Queue::fake();
    $this->server->update(['suspended_at' => now()]);
    Http::fake([
        '*/cluster/resources' => Http::response(['data' => [
            ['type' => 'qemu', 'id' => 'qemu/'.$this->server->vmid, 'status' => 'running', 'vmid' => $this->server->vmid, 'node' => $this->node->name],
        ]]),
        '*/config' => Http::response(serverConfigFixture()),
        '*' => Http::response(['data' => []]),
    ]);

    app(NodeStatusPollService::class)->handle($this->node);
    expect(changesSent())->toBe([]);

    $this->pause->end();
    app(NodeStatusPollService::class)->handle($this->node);
    expect(changesSent())->toHaveCount(1)->{0}->toEndWith('/status/stop');
});

it('unsuspends a server that runs already, and no other', function (string $state, int $status) {
    fakeProxmox(guestStatus($state));
    $this->server->update(['suspended_at' => now()]);

    $this->actingAs(admin())
        ->postJson("/api/admin/servers/{$this->server->uuid}/settings/unsuspend")
        ->assertStatus($status);

    expect($this->server->fresh()->isSuspended())->toBe($status !== 204)
        ->and(changesSent())->toBe([]);
})->with([
    'running' => ['running', 204],
    'stopped' => ['stopped', 409],
]);

it("leaves the nodes' guest networks as they are", function () {
    $this->node->forceFill(['agent_capabilities' => [GuestNetworkSettings::CAPABILITY]])->save();
    NetworkInterface::create(['node_id' => $this->node->id, 'name' => 'vmbr9', 'is_node_blocked' => true]);

    expect(app(GuestNetworkSettings::class)->for($this->node))->toBeNull();

    $this->pause->end();
    expect(app(GuestNetworkSettings::class)->for($this->node))->not->toBeNull();
});

it('looks at each VM once after the restore', function () {
    Queue::fake();
    Http::fake([
        '*/cluster/resources' => Http::response(['data' => []]),
        ...answeringNode(),
        '*' => Http::response(['data' => []]),
    ]);

    app()->call([new PollNodeStatusJob($this->node->id), 'handle']);
    app()->call([new PollNodeStatusJob($this->node->id), 'handle']);

    Queue::assertPushed(CompareNodeGuestsJob::class, 1);
    Queue::assertPushedOn(JobQueue::SYNC, CompareNodeGuestsJob::class);
});

it('flags a server whose VMID another VM got after the backup was made', function () {
    Http::fake(['*/config' => Http::response(['data' => [
        'name' => 'somebody-else', 'smbios1' => 'uuid=0f0f0f0f-0000-4000-8000-000000000000', 'net0' => 'virtio=AA:BB:CC:00:11:22,bridge=vmbr0',
    ]])]);

    app()->call([new CompareNodeGuestsJob($this->node->id), 'handle']);

    expect($this->server->fresh()->flag_reason)->toBe(ServerFlagReason::IDENTITY_MISMATCH)
        ->and(app(NodeComparisonService::class)->compare()->uncheckedNodes)->toHaveCount(0);
});

it('starts over when a node stops answering halfway', function () {
    Queue::fake();
    Http::fake(fn (): never => throw new ConnectionException('cURL error 7'));
    $comparison = app(NodeComparisonService::class);
    $comparison->polled($this->node);

    app()->call([new CompareNodeGuestsJob($this->node->id), 'handle']);
    expect($comparison->compare()->uncheckedNodes)->toHaveCount(1);

    $comparison->polled($this->node);
    Queue::assertPushed(CompareNodeGuestsJob::class, 2);
});

it('lists the servers without a VM, the VMs without a server, and what changes after the pause', function () {
    $serverOn = fn (array $attributes) => Server::factory()->create([
        'node_id' => $this->node->id, 'user_id' => $this->owner->id, 'storage_id' => $this->server->storage_id, ...$attributes,
    ]);
    $serverOn(['name' => 'gone', 'vmid' => 201])->raiseFlag(ServerFlagReason::GUEST_MISSING, []);
    $serverOn(['name' => 'replaced', 'vmid' => 202])->raiseFlag(ServerFlagReason::IDENTITY_MISMATCH, []);
    $serverOn(['name' => 'unpaid', 'vmid' => 203, 'suspended_at' => now()]);
    $serverOn(['name' => 'unpaid-off', 'vmid' => 204, 'suspended_at' => now()]);
    $serverOn(['name' => 'moving', 'vmid' => 205, 'lifecycle' => ServerLifecycle::MIGRATING]);
    app(GuestStateCache::class)->put($this->node, [203 => 'running', 204 => 'stopped', 301 => 'running', $this->server->vmid => 'running']);
    foreach ([301 => 'new', 203 => 'imported since the poll'] as $vmid => $name) {
        UnmanagedGuest::query()->create(['node_id' => $this->node->id, 'vmid' => $vmid, 'name' => $name, 'addresses' => []]);
    }
    // Its VM on the old node may be gone, so this one isn't undone.
    $moved = $serverOn(['name' => 'moved', 'vmid' => 206, 'lifecycle' => ServerLifecycle::MIGRATING]);
    ServerMigrationTransfer::create([
        'deployment_id' => $moved->deployments()->create([
            'type' => DeploymentType::MIGRATE, 'status' => DeploymentStatus::RUNNING, 'should_start_on_completion' => true, 'requested_at' => now(),
        ])->id,
        'server_id' => $moved->id,
        'source_node_id' => $this->node->id,
        'destination_node_id' => $this->node->id,
        'source_vmid' => 206,
        'destination_vmid' => 900,
        'destination_storage' => 'local-lvm',
        'disposition' => MigrationDisposition::Preserve,
        'was_running' => true,
        'source_destroy_requested_at' => now(),
    ]);
    // One that Proxmox was asked for goes on. The other is given up, since that was a day ago.
    foreach (['restored' => ['restore_requested_at' => now()->subDay()->getTimestamp()], 'not begun' => []] as $name => $context) {
        $serverOn(['name' => $name, 'vmid' => 207 + count($context), 'lifecycle' => ServerLifecycle::RESTORING_BACKUP])->deployments()->create([
            'type' => DeploymentType::RESTORE, 'status' => DeploymentStatus::RUNNING, 'should_start_on_completion' => true,
            'context' => $context, 'requested_at' => now()->subDay(),
        ]);
    }
    $away = Node::factory()->create(['status' => NodeStatus::UNREACHABLE, 'status_checked_at' => now()]);
    app(NodeComparisonService::class)->markCompared($this->node);

    $response = $this->actingAs(admin())->getJson('/api/admin/node-changes/comparison')->assertOk();

    expect($response->json('data.missing'))->toHaveCount(2)
        ->and($response->json('data.missing.0'))->toMatchArray([
            'name' => 'gone', 'owner_name' => $this->owner->name, 'node_name' => $this->node->display_name, 'vmid' => 201, 'is_replaced' => false,
        ])
        ->and($response->json('data.missing.1'))->toMatchArray(['name' => 'replaced', 'is_replaced' => true])
        ->and($response->json('data.unmanaged'))->toHaveCount(1)
        ->and($response->json('data.unmanaged.0'))->toMatchArray(['vmid' => 301, 'name' => 'new', 'state' => 'running'])
        ->and(collect($response->json('data.changing'))->pluck('change', 'name')->all())->toBe([
            'moved' => 'finish_migration', 'moving' => 'undo_migration', 'restored' => 'finish_restore', 'unpaid' => 'stop',
        ])
        ->and($response->json('data.unchecked_nodes'))->toBe([
            ['id' => $away->id, 'display_name' => $away->display_name, 'is_unreachable' => true],
        ]);
});

it('ends the pause, sends what was held back and records who did it', function () {
    Queue::fake();
    $this->pause->deferImport($this->server, ['net1']);

    $this->actingAs($admin = admin());
    $this->getJson('/api/admin/node-changes')->assertOk()->assertJsonPath('data.is_paused', true);
    $this->postJson('/api/admin/node-changes/resume')->assertNoContent();
    $this->postJson('/api/admin/node-changes/resume')->assertNoContent();
    $this->getJson('/api/admin/node-changes')->assertJsonPath('data.is_paused', false);

    Queue::assertPushed(FinishGuestImportJob::class, 1);
    Queue::assertPushed(FinishGuestImportJob::class, fn (FinishGuestImportJob $job): bool => $job->server->is($this->server) && $job->removeInterfaces === ['net1']);
    Queue::assertPushed(SyncPortForwardsJob::class, 1);
    Queue::assertPushed(ReconcileFirewallPoliciesJob::class, 1);
    Queue::assertPushed(ReconcileNodeAccessJob::class, 1);

    $entry = AuditLog::query()->where('event', AuditEvent::ADMIN_NODE_CHANGES_RESUMED)->sole();
    expect($entry->actor?->is($admin))->toBeTrue()
        ->and(DB::table('settings')->where('name', NodeChangePause::NAME)->exists())->toBeFalse();
});

it('takes a role that may change servers to end the pause', function () {
    $this->actingAs(operator([AdminPermission::SERVERS_READ]));

    $this->getJson('/api/admin/node-changes/comparison')->assertOk();
    $this->postJson('/api/admin/node-changes/resume')->assertForbidden();
});

it("tells an admin why a server can't be suspended", function () {
    fakeProxmox(guestStatus('running'));

    expect(fn () => app(ServerSuspensionService::class)->toggle($this->server))->toThrow(NodeChangesPausedException::class);
    expect($this->server->fresh()->isSuspended())->toBeFalse();
});
