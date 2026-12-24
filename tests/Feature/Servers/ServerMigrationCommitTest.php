<?php

use App\Actions\Server\MigrateServerAction;
use App\Data\Server\Migration\PortChangeData;
use App\Enums\Network\AddressState;
use App\Enums\Network\AddressStateReason;
use App\Enums\Server\DeploymentStatus;
use App\Enums\Server\DeploymentType;
use App\Enums\Server\MigrationDisposition;
use App\Enums\Server\MigrationTransport;
use App\Enums\Server\ServerFlagReason;
use App\Enums\Server\ServerLifecycle;
use App\Exceptions\Service\Server\MigrationRefusedException;
use App\Jobs\Node\SyncPortForwardsJob;
use App\Jobs\Server\CommitServerMigrationJob;
use App\Jobs\Server\MigrateVmJob;
use App\Jobs\Server\StartMigratedGuestJob;
use App\Jobs\Server\StopVmJob;
use App\Jobs\Server\SyncServerFirewallPoliciesJob;
use App\Models\Address;
use App\Models\AddressBlock;
use App\Models\AddressBlockGroup;
use App\Models\Cluster;
use App\Models\FirewallPolicy;
use App\Models\NetworkInterface;
use App\Models\Node;
use App\Models\ProvisioningRun;
use App\Models\Server;
use App\Models\Storage;
use App\Models\User;
use App\Services\Provisioners\ProvisioningService;
use App\Services\Servers\PortForwardService;
use App\Services\Servers\ServerAddressChangeService;
use App\Services\Servers\ServerMigrationService;
use App\Services\Servers\ServerNetworkService;
use App\Support\Anchor\AnchorProtocol;
use App\Support\Anchor\AnchorSnippetProtocol;
use Illuminate\Http\Client\Request;
use Illuminate\Queue\CallQueuedClosure;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->cluster = Cluster::factory()->create();
    $this->source = Node::factory()->create(['name' => 'pve1', 'display_name' => 'pve1', 'cluster_id' => $this->cluster->id]);
    $this->target = Node::factory()->create(['name' => 'pve2', 'display_name' => 'pve2', 'cluster_id' => $this->cluster->id]);

    $this->pool = AddressBlockGroup::factory()->create(['name' => 'Public /24']);
    $this->block = AddressBlock::factory()->for($this->pool, 'addressBlockGroup')
        ->create(['base_ip' => '192.0.2.0', 'gateway' => '192.0.2.1', 'prefix_length_from' => 24, 'prefix_length_to' => 32]);

    $this->sourceBridge = NetworkInterface::create(['node_id' => $this->source->id, 'name' => 'vmbr0']);
    $this->sourceBridge->addressBlockGroups()->attach($this->pool->id);

    $storage = Storage::factory()->create();
    $this->source->storages()->attach($storage);
    $this->target->storages()->attach($storage);

    $this->server = Server::factory()->create([
        'smbios_uuid' => FIXTURE_GUEST_UUID,
        'user_id' => User::factory(),
        'node_id' => $this->source->id,
        'network_interface_id' => $this->sourceBridge->id,
        'storage_id' => $storage->id,
        'vmid' => 150,
    ]);

    $this->held = Address::factory()->for($this->block)->create([
        'ip' => '192.0.2.10',
        'server_id' => $this->server->id,
        'state' => AddressState::Assigned,
    ]);
    $this->server->forceFill(['primary_ipv4_address_id' => $this->held->id])->save();

    // Deliberately no Http::fake here: Http::fake() merges its stubs and the
    // first match wins, so a per-test override registered afterwards would
    // never be reached. Each test arms the preflight it needs.
    $this->action = app(MigrateServerAction::class);
});

/** A destination with a same-named bridge on the same pool: the IP follows. */
function preservingDestination(NetworkInterface|Node $target, AddressBlockGroup $pool): NetworkInterface
{
    $bridge = NetworkInterface::create(['node_id' => $target->id, 'name' => 'vmbr0']);
    $bridge->addressBlockGroups()->attach($pool->id);

    return $bridge;
}

/** A destination fronting a different network, with one free address on it. */
function reallocatingDestination(Node $target): array
{
    $pool = AddressBlockGroup::factory()->create(['name' => 'Rack B /24']);
    $block = AddressBlock::factory()->for($pool, 'addressBlockGroup')
        ->create(['base_ip' => '198.51.100.0', 'gateway' => '198.51.100.1', 'prefix_length_from' => 24, 'prefix_length_to' => 32]);
    $free = Address::factory()->for($block)->create(['ip' => '198.51.100.20', 'server_id' => null]);

    $bridge = NetworkInterface::create(['node_id' => $target->id, 'name' => 'vmbr1']);
    $bridge->addressBlockGroups()->attach($pool->id);

    // New addresses need a cloud-init snippet there, which Anchor writes.
    $target->forceFill([
        'agent_uuid' => (string) Str::uuid(),
        'agent_secret' => str_repeat('k', 32),
        'agent_public_url' => 'https://anchor.example.com',
        'agent_enrolled_at' => now(),
        'agent_last_seen_at' => now(),
        'agent_protocol_min' => 1,
        'agent_protocol_max' => 1,
        'agent_capabilities' => [AnchorProtocol::PVE_PROXY_CAPABILITY, AnchorSnippetProtocol::CAPABILITY],
    ])->save();

    return [$bridge, $free];
}

it('queues a migrate deployment and marks the server migrating', function () {
    Bus::fake();
    fakeMigrationPreflight();
    preservingDestination($this->target, $this->pool);

    $deployment = $this->action->execute($this->server, $this->target, false);

    expect($deployment->type)->toBe(DeploymentType::MIGRATE)
        ->and($this->server->fresh()->lifecycle)->toBe(ServerLifecycle::MIGRATING)
        // Nothing has moved yet, so the row still describes where the guest is.
        ->and($this->server->fresh()->node_id)->toBe($this->source->id);

    expect($deployment->steps()->pluck('name')->all())->toBe(['migrate-vm', 'rebind-network']);
});

it('refuses a reallocation that was not acknowledged', function () {
    Bus::fake();
    fakeMigrationPreflight();
    reallocatingDestination($this->target);

    expect(fn () => $this->action->execute($this->server, $this->target, false))
        ->toThrow(MigrationRefusedException::class);
});

it('reserves the destination address before the task is issued, and leaves the old one assigned', function () {
    fakeMigrationPreflight();
    // Neutron's rule: the destination binding exists and is validated before
    // the guest is committed to the move, and the source is not released until
    // the destination is confirmed.
    Bus::fake();
    [, $free] = reallocatingDestination($this->target);

    $this->action->execute($this->server, $this->target, true);

    expect($free->fresh())
        ->state->toBe(AddressState::Reserved)
        ->state_reason->toBe(AddressStateReason::Migration)
        ->server_id->toBeNull();

    expect($this->held->fresh())
        ->state->toBe(AddressState::Assigned)
        ->server_id->toBe($this->server->id);
});

it('stops and restarts a running guest whose addresses cannot follow', function () {
    Bus::fake();
    fakeMigrationPreflight(['running' => true]);
    reallocatingDestination($this->target);

    $deployment = $this->action->execute($this->server, $this->target, true);

    expect($deployment->steps()->pluck('name')->all())
        ->toBe(['stop-vm', 'migrate-vm', 'rebind-network', 'start-vm']);

    // Shut down rather than killed: the guest's disks are what moves.
    Bus::assertChained([
        CallQueuedClosure::class,
        fn (StopVmJob $job) => $job->graceful,
        MigrateVmJob::class,
        CommitServerMigrationJob::class,
        StartMigratedGuestJob::class,
        CallQueuedClosure::class,
    ]);
});

it('ejects an ISO only the old node has before it asks Proxmox to move the guest', function (bool $isShared) {
    fakeProxmox([
        '*/qemu/*/migrate*' => fn (Request $request) => $request->method() === 'POST'
            ? Http::response(['data' => 'dummy-upid'])
            : Http::response(migratePreconditions(['local_disks' => $isShared ? [] : [
                ['volid' => 'local:iso/alpine.iso', 'cdrom' => 1, 'size' => 1024],
            ]])),
        '*/pending' => Http::response(['data' => [['key' => 'ide0', 'value' => 'local:iso/alpine.iso,media=cdrom']]]),
    ]);
    preservingDestination($this->target, $this->pool);

    expect(app(ServerMigrationService::class)->plan($this->server)->transportsEjectingMedia)
        ->toBe($isShared ? [MigrationTransport::Anchor] : [MigrationTransport::Anchor, MigrationTransport::Cluster]);

    $deployment = $this->action->execute($this->server, $this->target, false);
    $step = $deployment->steps()->where('name', 'migrate-vm')->firstOrFail();

    app()->call([new MigrateVmJob($step, $this->target->id, true), 'handle']);

    $writes = collect(Http::recorded())
        ->map(fn (array $pair) => $pair[0])
        ->filter(fn (Request $request) => $request->method() !== 'GET')
        ->map(fn (Request $request) => $request->method().' '.Str::afterLast($request->url(), '/'))
        ->values();

    expect($writes->all())->toBe($isShared ? ['POST migrate'] : ['PUT config', 'POST migrate'])
        ->and($step->fresh()->status)->toBe(DeploymentStatus::COMPLETED);
})->with(['on local storage' => [false], 'on shared storage' => [true]]);

it('commits the rebind only once the guest has landed', function () {
    fakeMigrationPreflight();

    $bridge = preservingDestination($this->target, $this->pool);
    $deployment = $this->action->execute($this->server, $this->target, false);
    $step = $deployment->steps()->where('name', 'rebind-network')->firstOrFail();

    (new CommitServerMigrationJob($step, $this->target->id, $bridge->id, MigrationDisposition::Preserve))
        ->handle(app(ServerNetworkService::class), app(PortForwardService::class), app(ProvisioningService::class), app(ServerAddressChangeService::class));

    expect($this->server->fresh())
        ->node_id->toBe($this->target->id)
        ->network_interface_id->toBe($bridge->id);

    // A preserving migration touches no address at all.
    expect($this->held->fresh())->server_id->toBe($this->server->id)->state->toBe(AddressState::Assigned);
});

it('gives a moved server the firewall policies of its new node, also when it keeps its addresses', function () {
    fakeMigrationPreflight();
    FirewallPolicy::factory()->create();

    $bridge = preservingDestination($this->target, $this->pool);
    $deployment = $this->action->execute($this->server, $this->target, false);
    $step = $deployment->steps()->where('name', 'rebind-network')->firstOrFail();

    (new CommitServerMigrationJob($step, $this->target->id, $bridge->id, MigrationDisposition::Preserve))
        ->handle(app(ServerNetworkService::class), app(PortForwardService::class), app(ProvisioningService::class), app(ServerAddressChangeService::class));

    Queue::assertPushed(SyncServerFirewallPoliciesJob::class, fn ($job) => $job->uniqueId() === (string) $this->server->id);
});

it('swaps the addresses over on a reallocating commit', function () {
    // The commit rewrites the guest's NIC and ipconfig0 on the destination, so
    // the whole config surface has to answer, not just the migrate preflight.
    fakeProxmox([
        '*/qemu/*/migrate*' => Http::response(migratePreconditions(), 200),
        '*/firewall/ipset*' => Http::response(['data' => []], 200),
    ]);

    [$bridge, $free] = reallocatingDestination($this->target);
    $deployment = $this->action->execute($this->server, $this->target, true);
    $step = $deployment->steps()->where('name', 'rebind-network')->firstOrFail();

    (new CommitServerMigrationJob(
        $step,
        $this->target->id,
        $bridge->id,
        MigrationDisposition::Reallocate,
        [$free->id],
        [$this->held->id],
    ))->handle(app(ServerNetworkService::class), app(PortForwardService::class), app(ProvisioningService::class), app(ServerAddressChangeService::class));

    expect($free->fresh())
        ->server_id->toBe($this->server->id)
        ->state->toBe(AddressState::Assigned)
        ->state_reason->toBeNull();

    expect($this->held->fresh())
        ->server_id->toBeNull()
        ->state->toBe(AddressState::Available);

    // The released address was the primary; a server cannot stay pointed at an
    // address it no longer holds.
    expect($this->server->fresh()->primary_ipv4_address_id)->not->toBe($this->held->id);

    // The owner has DNS records to update, so its page says which address it was.
    $change = $this->server->fresh()->address_change;
    expect($change->addresses)->toHaveCount(1)
        ->and($change->addresses[0]->from)->toBe($this->held->ip)
        ->and($change->addresses[0]->to)->toBe($free->ip)
        ->and($change->ports)->toBe([]);
});

it('keeps cloud-init from setting the guest up again when its addresses change', function (array $config, bool $isWritten) {
    fakeProxmox([
        '*/qemu/*/migrate*' => Http::response(migratePreconditions(['running' => true]), 200),
        '*/firewall/ipset*' => Http::response(['data' => []], 200),
        '*/config' => Http::response(serverConfigFixture($config), 200),
    ]);

    [$bridge, $free] = reallocatingDestination($this->target);
    $deployment = $this->action->execute($this->server, $this->target, true);
    $step = $deployment->steps()->where('name', 'rebind-network')->firstOrFail();

    (new CommitServerMigrationJob($step, $this->target->id, $bridge->id, MigrationDisposition::Reallocate, [$free->id], [$this->held->id]))
        ->handle(app(ServerNetworkService::class), app(PortForwardService::class), app(ProvisioningService::class), app(ServerAddressChangeService::class));

    if (! $isWritten) {
        expect(ProvisioningRun::count())->toBe(0);
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/api/v1/snippets/'));

        return;
    }

    // On the node the guest is on now, and removed with the provisioners' once
    // the guest has had time to start.
    $run = ProvisioningRun::sole();
    expect($run->node_id)->toBe($this->target->id)
        ->and($run->deadline_at)->not->toBeNull();

    Http::assertSent(fn (Request $request) => str_contains($request->url(), "/api/v1/snippets/{$run->snippet}")
        && str_contains($request->body(), 'bootcmd:'));
    Http::assertSent(fn (Request $request) => str_contains($request->url(), '/nodes/pve2/')
        && ($request->data()['cicustom'] ?? null) === 'vendor='.$run->volume());
})->with([
    'a Linux guest' => [['ostype' => 'l26'], true],
    // cloudbase-init has no equivalent.
    'a Windows guest' => [['ostype' => 'win11'], false],
    'a guest with cloud-init data of its own' => [['cicustom' => 'user=local:snippets/mine.yaml'], false],
]);

it('frees the reservation when the rebind fails for good', function () {
    Bus::fake();
    fakeMigrationPreflight();
    [, $free] = reallocatingDestination($this->target);
    $deployment = $this->action->execute($this->server, $this->target, true);
    $step = $deployment->steps()->where('name', 'rebind-network')->firstOrFail();
    $deployment->fail();

    (new CommitServerMigrationJob($step, $this->target->id, null, MigrationDisposition::Reallocate, [$free->id], [$this->held->id]))
        ->failed(new RuntimeException('the node went away'));

    expect($free->fresh())
        ->state->toBe(AddressState::Available)
        ->state_reason->toBeNull()
        ->server_id->toBeNull();
});

it('refuses to stack a migration on a server that is already busy', function () {
    fakeMigrationPreflight();
    preservingDestination($this->target, $this->pool);
    $admin = User::factory()->create(['is_root_admin' => true]);
    $this->server->forceFill(['lifecycle' => ServerLifecycle::INSTALLING])->save();

    $this->actingAs($admin)
        ->postJson("/api/admin/servers/{$this->server->uuid}/migration", ['node_id' => $this->target->id])
        ->assertStatus(409);
});

it('refuses a server that got busy while the nodes were asked', function () {
    preservingDestination($this->target, $this->pool);
    Http::fake([
        '*/qemu/*/migrate*' => function () {
            $this->server->update(['lifecycle' => ServerLifecycle::RESTORING_BACKUP]);

            return Http::response(migratePreconditions());
        },
        ...answeringNode(),
        '*' => Http::response(['data' => 'dummy-upid']),
    ]);

    $this->actingAs(User::factory()->create(['is_root_admin' => true]))
        ->postJson("/api/admin/servers/{$this->server->uuid}/migration", ['node_id' => $this->target->id])
        ->assertStatus(409)
        ->assertJsonPath('code', 'server_busy');

    expect($this->server->fresh()->lifecycle)->toBe(ServerLifecycle::RESTORING_BACKUP)
        ->and($this->server->deployments()->count())->toBe(0);
});

it('refuses to migrate a server whose placement is flagged', function () {
    // Every Proxmox URL a migration builds comes from `node_id`, and a flag is
    // the panel saying it is not sure that column is true.
    fakeMigrationPreflight();
    preservingDestination($this->target, $this->pool);
    $admin = User::factory()->create(['is_root_admin' => true]);
    $this->server->forceFill([
        'flagged_at' => now(),
        'flag_reason' => ServerFlagReason::UNREGISTERED_NODE,
    ])->save();

    $this->actingAs($admin)
        ->postJson("/api/admin/servers/{$this->server->uuid}/migration", ['node_id' => $this->target->id])
        ->assertStatus(409);

    $this->actingAs($admin)
        ->getJson("/api/admin/servers/{$this->server->uuid}/migration")
        ->assertStatus(409);
});

it('clears a flag a mid-flight poll left behind when it commits', function () {
    // A poll landing between the PVE task finishing and the rebind sees the
    // guest on the destination, re-homes it itself, and flags it because the
    // destination bridge does not carry a pool the server still holds. That
    // flag is stale by the time it is written, and it would block the sync.
    fakeProxmox([
        '*/qemu/*/migrate*' => Http::response(migratePreconditions(), 200),
        '*/firewall/ipset*' => Http::response(['data' => []], 200),
    ]);

    [$bridge, $free] = reallocatingDestination($this->target);
    $deployment = $this->action->execute($this->server, $this->target, true);
    $step = $deployment->steps()->where('name', 'rebind-network')->firstOrFail();

    $this->server->forceFill([
        'flagged_at' => now(),
        'flag_reason' => ServerFlagReason::UNREACHABLE_ADDRESSES,
        'flag_properties' => ['node' => 'pve2', 'bridge' => 'vmbr0', 'pools' => ['Public /24']],
    ])->save();

    (new CommitServerMigrationJob(
        $step,
        $this->target->id,
        $bridge->id,
        MigrationDisposition::Reallocate,
        [$free->id],
        [$this->held->id],
    ))->handle(app(ServerNetworkService::class), app(PortForwardService::class), app(ProvisioningService::class), app(ServerAddressChangeService::class));

    expect($this->server->fresh())
        ->flagged_at->toBeNull()
        ->flag_reason->toBeNull()
        ->node_id->toBe($this->target->id);
});

it('serves the plan and the preview over the admin API', function () {
    fakeMigrationPreflight();
    preservingDestination($this->target, $this->pool);
    $admin = User::factory()->create(['is_root_admin' => true]);

    // Nested data collections are wrapped by spatie/laravel-data the same way
    // a deployment's steps are (`data.steps.data.0`); the client unwraps it.
    $this->actingAs($admin)
        ->getJson("/api/admin/servers/{$this->server->uuid}/migration")
        ->assertOk()
        ->assertJsonPath('data.candidates.data.0.nodeName', 'pve2')
        ->assertJsonPath('data.candidates.data.0.disposition', MigrationDisposition::Preserve->value);

    $this->actingAs($admin)
        ->getJson("/api/admin/servers/{$this->server->uuid}/migration/{$this->target->id}")
        ->assertOk()
        ->assertJsonPath('data.preserved.data.0.ip', '192.0.2.10');
});

it('gives the addresses back and starts the guest again when Proxmox refuses the move', function () {
    runQueueInline();
    $stopped = false;
    Http::fake([
        '*/qemu/*/migrate' => fn (Request $request) => $request->method() === 'POST'
            ? Http::response(['data' => null, 'message' => 'no such cluster node'], 500)
            : Http::response(migratePreconditions(['running' => true]), 200),
        '*/status/shutdown' => function () use (&$stopped) {
            $stopped = true;

            return Http::response(['data' => 'dummy-upid'], 200);
        },
        '*/status/current' => Http::response(['data' => [
            'status' => 'stopped', 'uptime' => 0, 'cpu' => 0, 'maxmem' => 1024, 'mem' => 0,
        ]], 200),
        '*/tasks/*/status' => Http::response(taskStatusFixture()),
        ...answeringNode(),
        '*' => Http::response(['data' => 'dummy-upid'], 200),
    ]);
    [, $free] = reallocatingDestination($this->target);

    try {
        $this->action->execute($this->server, $this->target, true);
        $this->fail('The migration should not have finished.');
    } catch (Throwable $exception) {
        expect($exception->getMessage())->toContain('no such cluster node');
    }

    expect($stopped)->toBeTrue();
    Http::assertSent(fn (Request $request) => str_contains($request->url(), '/nodes/pve1/qemu/150/status/start'));

    expect($free->fresh())
        ->state->toBe(AddressState::Available)
        ->migration_deployment_id->toBeNull();

    expect($this->server->fresh())
        ->lifecycle->toBe(ServerLifecycle::MIGRATION_FAILED)
        ->isReady()->toBeTrue()
        ->and($this->server->deployments()->sole()->steps()->where('name', 'migrate-vm')->sole()->error_message)
        ->toContain('no such cluster node');
});

it('refuses to delete, start or unsuspend a server while it is being migrated', function () {
    Http::fake();
    $this->server->update(['lifecycle' => ServerLifecycle::MIGRATING, 'suspended_at' => now()]);
    $this->actingAs(admin());

    $this->deleteJson("/api/admin/servers/{$this->server->uuid}", ['no_purge' => true])
        ->assertStatus(409)
        ->assertJsonPath('message', 'This server is being migrated. Wait for the migration to finish before deleting it.');
    $this->deleteJson("/api/admin/servers/{$this->server->uuid}")->assertStatus(409);
    $this->postJson("/api/admin/servers/{$this->server->uuid}/power", ['command' => 'start'])->assertStatus(409);
    $this->postJson("/api/admin/servers/{$this->server->uuid}/settings/unsuspend")->assertStatus(409);

    expect($this->server->fresh()->lifecycle)->toBe(ServerLifecycle::MIGRATING);
    Http::assertNothingSent();
});

it('keeps a server usable after a failed migration, and lets an admin dismiss it', function () {
    $this->server->update(['lifecycle' => ServerLifecycle::MIGRATION_FAILED]);

    // In the client area it is a server like any other, for its owner and for staff.
    foreach ([$this->server->user, admin()] as $viewer) {
        $this->actingAs($viewer)
            ->getJson("/api/client/servers/{$this->server->uuid}")
            ->assertOk()
            ->assertJsonPath('data.lifecycle', 'ready');
    }

    $this->actingAs($this->server->user)
        ->getJson("/api/client/servers/{$this->server->uuid}/backups")
        ->assertOk();

    $this->actingAs(admin());
    $this->getJson("/api/admin/servers/{$this->server->id}")->assertJsonPath('data.lifecycle', 'migration_failed');
    $this->getJson('/api/admin/servers?filter[status]=failed')->assertJsonPath('items.0.id', $this->server->id);

    $this->deleteJson("/api/admin/servers/{$this->server->uuid}/migration/failure")->assertNoContent();
    expect($this->server->fresh()->lifecycle)->toBe(ServerLifecycle::READY);

    $this->deleteJson("/api/admin/servers/{$this->server->uuid}/migration/failure")->assertStatus(409);
});

it('releases addresses left reserved by a migration that is over, and only those', function () {
    $address = fn (string $ip, ?int $deployment) => Address::factory()->for($this->block)->create([
        'ip' => $ip,
        'server_id' => null,
        'state' => AddressState::Reserved,
        'state_reason' => AddressStateReason::Migration,
        'migration_deployment_id' => $deployment,
    ]);
    $deployment = fn (DeploymentStatus $status) => $this->server->deployments()->create([
        'type' => DeploymentType::MIGRATE,
        'status' => $status,
        'should_start_on_completion' => false,
        'requested_at' => now(),
        'started_at' => now(),
    ]);

    $running = $deployment(DeploymentStatus::RUNNING);
    $held = $address('192.0.2.30', $running->id);
    $leaked = $address('192.0.2.31', $deployment(DeploymentStatus::FAILED)->id);
    // From before the link, or after its server was deleted. Kept while a
    // migration that might own it is running.
    $unlinked = $address('192.0.2.32', null);

    $this->artisan('maintenance:prune-deployments')->assertSuccessful();

    expect($held->fresh()->state)->toBe(AddressState::Reserved)
        ->and($leaked->fresh()->state)->toBe(AddressState::Available)
        ->and($unlinked->fresh()->state)->toBe(AddressState::Reserved);

    $running->update(['status' => DeploymentStatus::COMPLETED]);
    $this->artisan('maintenance:prune-deployments')->assertSuccessful();

    expect($unlinked->fresh()->state)->toBe(AddressState::Available);
});

it('gives up on a migration whose jobs are gone', function (DeploymentStatus $status) {
    $this->server->update(['lifecycle' => ServerLifecycle::MIGRATING]);
    $deployment = $this->server->deployments()->create([
        'type' => DeploymentType::MIGRATE,
        'status' => $status,
        'should_start_on_completion' => false,
        'requested_at' => now()->subDays(2),
        'started_at' => $status === DeploymentStatus::PENDING ? null : now()->subDays(2),
    ]);

    $this->artisan('maintenance:prune-deployments')->assertSuccessful();

    expect($this->server->fresh()->lifecycle)->toBe(ServerLifecycle::MIGRATION_FAILED)
        ->and($deployment->fresh()->status)->toBe(DeploymentStatus::FAILED);
})->with([DeploymentStatus::PENDING, DeploymentStatus::RUNNING]);

it('gives a moved server a free public port when its own is out of range or taken', function () {
    Queue::fake();
    $bridge = NetworkInterface::create([
        'node_id' => $this->target->id,
        'name' => 'vmbr0',
        'port_forward_start' => 30000,
        'port_forward_end' => 30003,
        'public_address' => '198.51.100.7',
    ]);
    $bridge->addressBlockGroups()->attach($this->pool->id);
    $this->server->networkInterface->update([
        'port_forward_start' => 20000,
        'port_forward_end' => 40000,
        'public_address' => '203.0.113.5',
    ]);

    $neighbor = Server::factory()->create(['node_id' => $this->target->id, 'network_interface_id' => $bridge->id]);
    $neighbor->portForwards()->create(['protocol' => 'tcp', 'public_port' => 30001, 'private_port' => 22]);

    $forward = fn (int $public, int $private) => $this->server->portForwards()
        ->create(['protocol' => 'tcp', 'public_port' => $public, 'private_port' => $private]);
    $outOfRange = $forward(20000, 22);
    $taken = $forward(30001, 80);
    $fits = $forward(30002, 443);
    $noRoom = $forward(40000, 25);

    fakeMigrationPreflight();
    $deployment = $this->action->execute($this->server, $this->target, false);
    $step = $deployment->steps()->where('name', 'rebind-network')->firstOrFail();

    (new CommitServerMigrationJob($step, $this->target->id, $bridge->id, MigrationDisposition::Preserve))
        ->handle(app(ServerNetworkService::class), app(PortForwardService::class), app(ProvisioningService::class), app(ServerAddressChangeService::class));

    expect($outOfRange->fresh()->public_port)->toBe(30000)
        ->and($taken->fresh()->public_port)->toBe(30003)
        ->and($fits->fresh()->public_port)->toBe(30002)
        // Four ports, and the neighbor has one.
        ->and($noRoom->fresh())->toBeNull()
        ->and(collect($this->server->fresh()->address_change->ports)->map(fn (PortChangeData $port) => [$port->privatePort, $port->from, $port->to])->all())
        ->toBe([
            [22, '203.0.113.5:20000', '198.51.100.7:30000'],
            [80, '203.0.113.5:30001', '198.51.100.7:30003'],
            [443, '203.0.113.5:30002', '198.51.100.7:30002'],
            [25, '203.0.113.5:40000', null],
        ]);

    foreach ([$this->source, $this->target] as $node) {
        Queue::assertPushed(SyncPortForwardsJob::class, fn (SyncPortForwardsJob $job) => (fn () => $this->nodeId)->call($job) === $node->id);
    }
});
