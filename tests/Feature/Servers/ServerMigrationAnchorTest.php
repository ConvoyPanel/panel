<?php

use App\Actions\Server\MigrateServerAction;
use App\Enums\Audit\AuditEvent;
use App\Enums\Network\AddressState;
use App\Enums\Network\AddressStateReason;
use App\Enums\Server\DeploymentStatus;
use App\Enums\Server\DeploymentType;
use App\Enums\Server\MigrationDisposition;
use App\Enums\Server\MigrationTransport;
use App\Enums\Server\ProgressMode;
use App\Enums\Server\ServerFlagReason;
use App\Enums\Server\ServerLifecycle;
use App\Enums\Server\UncheckedGuest;
use App\Exceptions\Http\Node\NoQuorumException;
use App\Exceptions\Http\Server\GuestIdentityException;
use App\Exceptions\Proxmox\AgentUnavailableException;
use App\Exceptions\Proxmox\RequestException;
use App\Exceptions\Service\Anchor\AnchorRequestException;
use App\Exceptions\Service\Server\MigrationCanceledException;
use App\Exceptions\Service\Server\MigrationRefusedException;
use App\Jobs\Middleware\GiveUpOnFailure;
use App\Jobs\Server\CommitServerMigrationJob;
use App\Jobs\Server\DestroySourceGuestJob;
use App\Jobs\Server\ExportGuestJob;
use App\Jobs\Server\FinishMigrationJob;
use App\Jobs\Server\InstallMigratedGuestJob;
use App\Jobs\Server\RemoveMigrationCopyJob;
use App\Jobs\Server\RestartSourceGuestJob;
use App\Jobs\Server\StopVmJob;
use App\Models\Address;
use App\Models\AddressBlock;
use App\Models\AddressBlockGroup;
use App\Models\AuditLog;
use App\Models\Backup;
use App\Models\Cluster;
use App\Models\DeploymentStep;
use App\Models\NetworkInterface;
use App\Models\Node;
use App\Models\Server;
use App\Models\ServerDisk;
use App\Models\ServerMigrationTransfer;
use App\Models\Storage;
use App\Models\User;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use App\Services\Anchor\AnchorMigrationClient;
use App\Services\Nodes\ServerPlacementService;
use App\Services\Proxmox\Server\ProxmoxMigrationClient;
use App\Services\Servers\AnchorMigrationRollbackService;
use App\Services\Servers\CutOffExportService;
use App\Services\Servers\MediaEjectService;
use App\Services\Servers\MigrationOnbootService;
use App\Services\Servers\ServerMigrationService;
use App\Support\Anchor\AnchorMigrationProtocol;
use App\Support\Anchor\AnchorProtocol;
use App\Support\Anchor\AnchorSnippetProtocol;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Queue\QueueServiceProvider;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Laravel\SerializableClosure\SerializableClosure;

/**
 * The Anchor transport, end to end and in every way it can fail.
 *
 * Almost all of these assert an *order*, not a set. The whole safety argument
 * of docs/migration-anchor-contract.md is that the source guest outlives the
 * destination's verification, and "the destroy happened" is not the property
 * that matters -- "the destroy happened after the verify" is. So the suite
 * reads `Http::recorded()` back as a labeled sequence and asserts on that.
 */
beforeEach(function (): void {
    // The suite fakes the queue globally, which would make every chain in this
    // file a no-op. Put the real one back and run it inline, so what is under
    // test is the chain as it is actually dispatched rather than a list of
    // jobs a test hand-assembled in the order it expected.
    app()->register(QueueServiceProvider::class, true);
    Queue::clearResolvedInstance('queue');
    config()->set('queue.default', 'sync');

    // Two clusters, not one. That is what selects this transport, and a test
    // that put both nodes in one cluster would be exercising `qm migrate`.
    $this->sourceCluster = Cluster::factory()->create();
    $this->destinationCluster = Cluster::factory()->create();

    $this->source = Node::factory()->create([
        'name' => 'pve1',
        'display_name' => 'pve1',
        'fqdn' => 'pve1.example.com',
        'cluster_id' => $this->sourceCluster->id,
        ...anchorColumns('pve1'),
    ]);

    $this->target = Node::factory()->create([
        'name' => 'pve2',
        'display_name' => 'pve2',
        'fqdn' => 'pve2.example.com',
        'cluster_id' => $this->destinationCluster->id,
        ...anchorColumns('pve2'),
    ]);

    // One storage definition per cluster, same name on both. The restore needs
    // somewhere to put the disks and the panel matches by name, exactly as it
    // matches bridges.
    $this->sourceStorage = Storage::factory()->create(['name' => 'local-lvm', 'cluster_id' => $this->sourceCluster->id]);
    $this->destinationStorage = Storage::factory()->create(['name' => 'local-lvm', 'cluster_id' => $this->destinationCluster->id]);
    $this->source->storages()->attach($this->sourceStorage);
    $this->target->storages()->attach($this->destinationStorage);

    $this->pool = AddressBlockGroup::factory()->create(['name' => 'Public /24']);
    $this->block = AddressBlock::factory()->for($this->pool, 'addressBlockGroup')->create([
        'base_ip' => '192.0.2.0',
        'gateway' => '192.0.2.1',
        'prefix_length_from' => 24,
        'prefix_length_to' => 32,
    ]);

    // A same-named bridge on the same pool on both sides: the addresses
    // follow, so these tests are about the transport and not about IPAM.
    $this->sourceBridge = NetworkInterface::create(['node_id' => $this->source->id, 'name' => 'vmbr0']);
    $this->sourceBridge->addressBlockGroups()->attach($this->pool->id);
    $this->targetBridge = NetworkInterface::create(['node_id' => $this->target->id, 'name' => 'vmbr0']);
    $this->targetBridge->addressBlockGroups()->attach($this->pool->id);

    $this->server = Server::factory()->create([
        'user_id' => User::factory(),
        'node_id' => $this->source->id,
        'network_interface_id' => $this->sourceBridge->id,
        'storage_id' => $this->sourceStorage->id,
        'vmid' => 150,
        'disk' => 34359738368,
        'smbios_uuid' => MIGRATED_GUEST_UUID,
    ]);

    $this->held = Address::factory()->for($this->block)->create([
        'ip' => '192.0.2.10',
        'server_id' => $this->server->id,
        'state' => AddressState::Assigned,
    ]);
    $this->server->forceFill(['primary_ipv4_address_id' => $this->held->id])->save();

    $this->action = app(MigrateServerAction::class);
    $this->service = app(ServerMigrationService::class);
});

/** The SMBIOS UUID that says a VM is the server's, on either node. */
const MIGRATED_GUEST_UUID = '8d5d6c0a-4b1f-4e0e-9a53-3b1f0f2b7c11';

/** A VM's config with the server's UUID in it. */
function guestConfig(array $config): array
{
    return ['data' => ['smbios1' => 'uuid='.MIGRATED_GUEST_UUID, ...$config]];
}

/** The agent columns an enrolled, online, migration-capable node carries. */
function anchorColumns(string $name): array
{
    return [
        'agent_uuid' => (string) Str::uuid(),
        'agent_secret' => str_repeat('k', 32),
        'agent_public_url' => "https://anchor-{$name}.example.com",
        'agent_enrolled_at' => now(),
        'agent_last_seen_at' => now(),
        'agent_protocol_min' => 1,
        'agent_protocol_max' => 1,
        'agent_capabilities' => [
            AnchorProtocol::PVE_PROXY_CAPABILITY,
            AnchorMigrationProtocol::EXPORT_CAPABILITY,
            AnchorMigrationProtocol::INSTALL_CAPABILITY,
            AnchorSnippetProtocol::CAPABILITY,
        ],
    ];
}

/** One Anchor job record, shaped the way the agent publishes it. */
function anchorJob(string $id, string $status, array $extra = []): array
{
    return array_merge([
        'id' => $id,
        'status' => $status,
        'progress' => $status === 'completed' ? 100 : 40,
        'downloaded' => 0,
        'total' => null,
        'error' => null,
    ], $extra);
}

/** A finished export, with everything the install side needs from it. */
function finishedExport(array $extra = []): array
{
    return anchorJob('job-export', 'completed', array_merge([
        'artifact' => 'artifact-1',
        'sha256' => str_repeat('a', 64),
        'size' => 8_000_000_000,
        'path' => '/var/lib/vz/dump/vzdump-qemu-150.vma.zst',
    ], $extra));
}

/**
 * Every endpoint a whole Anchor migration touches, with the two Anchor jobs
 * reporting whatever the caller wants.
 *
 * First match wins in `Http::fake`, so the overrides go in front. Each test
 * replaces exactly the one response it is about.
 */
function fakeAnchorMigration(array $overrides = [], array $config = []): void
{
    $disk = $config['disk'] ?? 'local-lvm:vm-150-disk-0,size=32G';

    // `+` rather than array_merge: the overrides have to keep both their value
    // and their position, because Http::fake matches in insertion order and a
    // pattern behind the `*` catch-all is a pattern that never fires.
    Http::fake($overrides + [
        // Proxmox, source side.
        '*/qemu/*/migrate*' => Http::response(migratePreconditions(), 200),
        'https://anchor-pve1.example.com/api/v1/pve/*/qemu/150/config*' => Http::response(guestConfig(['scsi0' => $disk]), 200),
        // Proxmox, destination side. `cluster/nextid?vmid=N` is PVE's "is this
        // one free" -- an error means taken. 150 is taken on pve2, which is
        // the case this transport exists for, so the panel allocates 900.
        'https://anchor-pve2.example.com/api/v1/pve/*/cluster/nextid*' => function (Request $request) {
            return str_contains($request->url(), 'vmid=150')
                ? Http::response(['errors' => ['vmid' => 'VM 150 already exists']], 400)
                : Http::response(['data' => 900], 200);
        },
        'https://anchor-pve2.example.com/api/v1/pve/*/qemu/*/config*' => Http::response(guestConfig(['scsi0' => $disk]), 200),
        '*/tasks/*/status' => Http::response(taskStatusFixture(), 200),
        // The guest's power state, which the stop and start steps poll.
        '*/status/current*' => Http::response(['data' => [
            'status' => 'stopped', 'uptime' => 0, 'cpu' => 0, 'maxmem' => 1024, 'mem' => 0,
        ]], 200),

        '*/cluster/status' => Http::response(['data' => []], 200),
        '*/pending' => Http::response(['data' => []], 200),

        // Anchor, source side.
        '*/api/v1/templates/exports' => Http::response(anchorJob('job-export', 'pending'), 202),
        '*/api/v1/templates/jobs/*' => Http::response(finishedExport(), 200),
        // Same path the destination downloads from: the agent serves GET and
        // DELETE on one route. Pinning a made-up /api/v1 path here is what let
        // a wrong discard URL reach a live migration.
        '*/artifacts/*' => Http::response(['status' => 'ok'], 200),

        // Anchor, destination side.
        '*/api/v1/templates/installs' => Http::response(anchorJob('job-install', 'pending'), 202),
        '*/api/v1/templates/installs/*' => Http::response(anchorJob('job-install', 'completed'), 200),

        // The source guest is gone once the destroy has run.
        '*/cluster/resources*' => Http::response(['data' => []], 200),
        '*/nodes/*/storage' => Http::response(['data' => []]),
        '*' => Http::response(['data' => 'UPID:task'], 200),
    ]);
}

/**
 * Every request made, as a list of labels in the order they went out.
 *
 * @return array<int, string>
 */
function anchorCallSequence(): array
{
    return collect(Http::recorded())
        ->map(function (array $pair) {
            /** @var Request $request */
            $request = $pair[0];
            $url = $request->url();
            $method = $request->method();

            return match (true) {
                str_contains($url, '/templates/exports') => 'export',
                str_contains($url, '/templates/jobs') && $method === 'GET' => 'export-status',
                str_contains($url, '/templates/jobs') && $method === 'DELETE' => 'export-cancel',
                str_contains($url, '/artifacts/') && $method === 'DELETE' => 'discard',
                str_contains($url, '/templates/installs') && $method === 'POST' => 'install',
                str_contains($url, '/templates/installs') && $method === 'GET' => 'install-status',
                str_contains($url, '/templates/installs') && $method === 'DELETE' => 'install-cancel',
                str_contains($url, 'pve2.example.com') && str_contains($url, '/config') => 'verify-destination',
                str_contains($url, 'pve1.example.com') && str_contains($url, '/config') => 'read-source-config',
                str_contains($url, 'pve2.example.com') && $method === 'DELETE' => 'destroy-destination',
                str_contains($url, 'pve1.example.com') && $method === 'DELETE' => 'destroy-source',
                str_contains($url, '/status/start') => 'start',
                str_contains($url, '/status/stop') => 'stop',
                str_contains($url, '/status/shutdown') => 'shutdown',
                default => 'other',
            };
        })
        ->reject(fn (string $label) => $label === 'other')
        ->values()
        ->all();
}

it('picks the Anchor transport for a node outside the cluster, and says what it costs', function (): void {
    fakeAnchorMigration();

    $plan = $this->service->plan($this->server);

    expect($plan->candidates)->toHaveCount(1);

    $candidate = $plan->candidates[0];

    expect($candidate->nodeId)->toBe($this->target->id)
        ->and($candidate->transport)->toBe(MigrationTransport::Anchor)
        ->and($candidate->disposition)->toBe(MigrationDisposition::Preserve)
        // The cost, attached to the thing it is a cost of: this transport
        // cannot move a running guest, and the operator is told the size of
        // what has to cross the wire before they commit to it.
        ->and($candidate->canMigrateOnline)->toBeFalse()
        ->and($candidate->estimatedTransferBytes)->toBe(34359738368);
});

/**
 * Put pve2 in pve1's cluster, the way the panel records one: a single storage
 * row per name for the whole cluster, linked to both members.
 */
function joinSourceCluster(object $test): void
{
    $test->target->forceFill(['cluster_id' => $test->sourceCluster->id])->save();
    $test->target->storages()->detach($test->destinationStorage);
    $test->target->storages()->attach($test->sourceStorage);
}

it('offers a member qm migrate first and the Anchor transport as well', function (): void {
    fakeAnchorMigration();
    joinSourceCluster($this);

    $plan = $this->service->plan($this->server->fresh());

    expect($plan->candidates)->toHaveCount(2)
        ->and($plan->candidates[0]->nodeId)->toBe($this->target->id)
        ->and($plan->candidates[0]->transport)->toBe(MigrationTransport::Cluster)
        ->and($plan->candidates[0]->estimatedTransferBytes)->toBeNull()
        ->and($plan->candidates[1]->nodeId)->toBe($this->target->id)
        ->and($plan->candidates[1]->transport)->toBe(MigrationTransport::Anchor)
        ->and($plan->candidates[1]->disposition)->toBe(MigrationDisposition::Preserve)
        ->and($plan->candidates[1]->estimatedTransferBytes)->toBe(34359738368);
});

it('offers a member only qm migrate when Anchor cannot copy the guest', function (): void {
    fakeAnchorMigration();
    joinSourceCluster($this);
    $this->target->forceFill(['agent_capabilities' => [AnchorProtocol::PVE_PROXY_CAPABILITY]])->save();

    $plan = $this->service->plan($this->server->fresh());

    expect($plan->candidates)->toHaveCount(1)
        ->and($plan->candidates[0]->transport)->toBe(MigrationTransport::Cluster);
});

it('keeps using qm migrate for a member by default', function (): void {
    // Only the chain's shape is in question here, not `qm migrate` itself.
    Bus::fake();
    fakeAnchorMigration();
    joinSourceCluster($this);

    $deployment = $this->action->execute($this->server->fresh(), $this->target->fresh(), false);

    expect($deployment->steps()->orderBy('sequence')->pluck('name')->all())->toBe(['migrate-vm', 'rebind-network'])
        ->and(ServerMigrationTransfer::count())->toBe(0);
});

it('copies the guest between members with Anchor when the operator picks it', function (): void {
    fakeAnchorMigration();
    joinSourceCluster($this);

    $this->action->execute($this->server->fresh(), $this->target->fresh(), false, MigrationTransport::Anchor);

    // The same order as between clusters.
    expect(anchorCallSequence())->toBe([
        // Whose VM it is, for its disk usage and for the move, then whether it starts with its node.
        'read-source-config',
        'read-source-config',
        'read-source-config',
        'export',
        'export-status',
        'install',
        'install-status',
        'verify-destination',
        'read-source-config',
        'discard',
        // Whose VM it is, once more, right before it's deleted.
        'read-source-config',
        'destroy-source',
    ]);

    // /etc/pve is shared, but each node has its own Anchor: the export goes to
    // the one holding the guest and the install to the destination's.
    $export = collect(Http::recorded())->first(fn (array $pair) => str_contains($pair[0]->url(), '/templates/exports'))[0];
    $install = installRequest();

    expect($export->url())->toStartWith($this->source->agent_public_url)
        ->and(tokenClaims($export->header('Authorization')[0])['aud'])->toBe($this->source->agent_uuid)
        ->and($install->url())->toStartWith($this->target->agent_public_url)
        ->and(tokenClaims($install->header('Authorization')[0])['aud'])->toBe($this->target->agent_uuid);

    // VMIDs are cluster-wide and the source still holds 150 while the copy is
    // made, so the copy gets the next free one. Asking Proxmox whether 150 is
    // free would only say no.
    expect(tokenClaims($install->header('Authorization')[0])['template'])
        ->vmid->toBe(900)
        ->storage->toBe('local-lvm');

    Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'cluster/nextid') && str_contains($request->url(), 'vmid=150'));

    expect($this->server->fresh())
        ->node_id->toBe($this->target->id)
        ->vmid->toBe(900)
        // One storage row per name in a cluster: the server stays on it.
        ->storage_id->toBe($this->sourceStorage->id)
        ->network_interface_id->toBe($this->targetBridge->id)
        ->lifecycle->toBe(ServerLifecycle::READY);
});

it('gives the copy a VMID no server in the cluster holds', function (): void {
    fakeAnchorMigration();
    joinSourceCluster($this);

    // Another server on the destination already has the VMID Proxmox would
    // hand out next.
    Server::factory()->create(['node_id' => $this->target->id, 'vmid' => 900, 'storage_id' => $this->sourceStorage->id]);

    $this->action->execute($this->server->fresh(), $this->target->fresh(), false, MigrationTransport::Anchor);

    expect(ServerMigrationTransfer::firstOrFail())
        ->source_vmid->toBe(150)
        ->destination_vmid->toBe(901)
        ->and($this->server->fresh()->vmid)->toBe(901);
});

it('copies the guest with Anchor when Proxmox refuses to migrate it to the member', function (): void {
    fakeAnchorMigration(['*/qemu/*/migrate*' => Http::response(migratePreconditions([
        'allowed_nodes' => [],
        'not_allowed_nodes' => ['pve2' => ['unavailable_storages' => ['local-lvm']]],
    ]), 200)]);
    joinSourceCluster($this);

    $plan = $this->service->plan($this->server->fresh());

    expect($plan->candidates[0])
        ->transport->toBe(MigrationTransport::Cluster)
        ->disposition->toBe(MigrationDisposition::Blocked)
        ->and($plan->candidates[1])
        ->transport->toBe(MigrationTransport::Anchor)
        ->disposition->toBe(MigrationDisposition::Preserve);

    // Named or not at all: without it a member gets `qm migrate`, and an
    // offline copy under a new VMID isn't something to fall into unasked.
    expect(fn () => $this->action->execute($this->server->fresh(), $this->target->fresh(), false))
        ->toThrow(MigrationRefusedException::class, 'local-lvm');

    $this->action->execute($this->server->fresh(), $this->target->fresh(), false, MigrationTransport::Anchor);

    expect(anchorCallSequence())->toContain('destroy-source')
        ->and($this->server->fresh())
        ->node_id->toBe($this->target->id)
        ->vmid->toBe(900);
});

it('refuses qm migrate to a node outside the cluster', function (): void {
    fakeAnchorMigration();

    expect(fn () => $this->action->execute($this->server, $this->target, false, MigrationTransport::Cluster))
        ->toThrow(MigrationRefusedException::class, "pve2 isn't in this server's cluster");

    expect($this->server->fresh()->lifecycle)->toBe(ServerLifecycle::READY)
        ->and(anchorCallSequence())->toBe([]);
});

it('takes the transport over the admin API', function (): void {
    fakeAnchorMigration();
    joinSourceCluster($this);
    $admin = User::factory()->create(['is_root_admin' => true]);

    $this->actingAs($admin)
        ->getJson("/api/admin/servers/{$this->server->uuid}/migration/{$this->target->id}?transport=anchor")
        ->assertOk()
        ->assertJsonPath('data.candidate.transport', 'anchor');

    $this->actingAs($admin)
        ->postJson("/api/admin/servers/{$this->server->uuid}/migration", ['node_id' => $this->target->id, 'transport' => 'teleport'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('transport');

    $this->actingAs($admin)
        ->postJson("/api/admin/servers/{$this->server->uuid}/migration", ['node_id' => $this->target->id, 'transport' => 'anchor'])
        ->assertCreated();

    expect($this->server->fresh())->node_id->toBe($this->target->id)->vmid->toBe(900);
});

it('runs export, install, verify and only then destroys the source', function (): void {
    fakeAnchorMigration();

    $deployment = $this->action->execute($this->server, $this->target, false);

    expect($deployment->steps()->orderBy('sequence')->pluck('name')->all())->toBe([
        'export-guest',
        'install-guest',
        'verify-guest',
        'discard-artifact',
        'destroy-source',
        'rebind-network',
    ]);

    // The ordering, not the membership. Everything else in this file exists to
    // defend the position of `destroy-source` in this list.
    expect(anchorCallSequence())->toBe([
        // Whose VM it is, for its disk usage and for the move, then whether it starts with its node.
        'read-source-config',
        'read-source-config',
        'read-source-config',
        'export',
        'export-status',
        'install',
        'install-status',
        'verify-destination',
        'read-source-config',
        'discard',
        // Whose VM it is, once more, right before it's deleted.
        'read-source-config',
        'destroy-source',
    ]);

    expect($this->server->fresh())
        ->node_id->toBe($this->target->id)
        ->vmid->toBe(900)
        ->storage_id->toBe($this->destinationStorage->id)
        ->network_interface_id->toBe($this->targetBridge->id)
        ->lifecycle->toBe(ServerLifecycle::READY);

    // A preserving migration touches no address at all.
    expect($this->held->fresh())->server_id->toBe($this->server->id)->state->toBe(AddressState::Assigned);
});

it('stops the guest before exporting it and starts it again on the destination', function (): void {
    fakeAnchorMigration(['*/qemu/*/migrate*' => Http::response(migratePreconditions(['running' => true]), 200)]);

    $deployment = $this->action->execute($this->server, $this->target, false);

    expect($deployment->steps()->orderBy('sequence')->pluck('name')->all())->toBe([
        'stop-vm',
        'export-guest',
        'install-guest',
        'verify-guest',
        'discard-artifact',
        'destroy-source',
        'rebind-network',
        'start-vm',
    ]);

    $sequence = anchorCallSequence();

    // The archive is taken from a guest that is not writing to its disks, and
    // the downtime ends when the destination guest starts. Both ends of that
    // sentence are assertions.
    expect(array_search('shutdown', $sequence, true))->toBeLessThan(array_search('export', $sequence, true))
        ->and(array_search('start', $sequence, true))->toBeGreaterThan(array_search('destroy-source', $sequence, true));

    // Shut down, not killed, so the archive has what the guest last wrote.
    // Proxmox kills it only if it hasn't stopped in time.
    expect($sequence)->not->toContain('stop');
    Http::assertSent(fn (Request $request) => str_contains($request->url(), '/status/shutdown')
        && $request->data() === ['timeout' => StopVmJob::SHUTDOWN_TIMEOUT, 'forceStop' => true]);
});

// Nodes outside one cluster can hold the same VMID. On a storage both use, a
// disk named for the source's VMID can be the copy just restored, so the
// source is destroyed without `destroy-unreferenced-disks`.
it('destroys the source guest without touching disks its config does not list', function (): void {
    fakeAnchorMigration();

    $this->action->execute($this->server, $this->target, false);

    $deletes = collect(Http::recorded())
        ->map(fn (array $pair) => $pair[0])
        ->filter(fn ($request) => $request->method() === 'DELETE'
            && str_contains($request->url(), 'pve1.example.com')
            && preg_match('#/qemu/\d+\?#', $request->url()));

    expect($deletes)->toHaveCount(1)
        ->and($deletes->first()->url())->toEndWith('?purge=1');
});

it('carries the artifact hash and the destination VMID through to the install', function (): void {
    fakeAnchorMigration();

    $this->action->execute($this->server, $this->target, false);

    $install = installRequest();

    expect($install)->not->toBeNull();

    // The work order travels inside the token, so this is what the agent will
    // actually act on. A hash in the body and not in the token would be a hash
    // an attacker could swap.
    $claims = tokenClaims($install->header('Authorization')[0] ?? '');

    expect($claims['template']['action'])->toBe('install')
        ->and($claims['template']['sha256'])->toBe(str_repeat('a', 64))
        ->and($claims['template']['vmid'])->toBe(900)
        ->and($claims['template']['storage'])->toBe('local-lvm')
        ->and($claims['template']['url'])->toContain('/artifacts/artifact-1')
        // One artifact, one audience: the download token names the artifact
        // and is minted for the source node, not for the panel or the fleet.
        ->and($claims['template']['url'])->toContain('token=');
});

it('mints a download token that names one artifact and one node', function (): void {
    fakeAnchorMigration();

    $this->action->execute($this->server, $this->target, false);

    $install = installRequest();

    $url = tokenClaims($install->header('Authorization')[0] ?? '')['template']['url'];
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

    $fetch = tokenClaims('Bearer '.$query['token']);

    expect($fetch['template'])->toBe(['action' => 'fetch', 'artifact' => 'artifact-1'])
        ->and($fetch['aud'])->toBe($this->source->agent_uuid);
});

/** The POST that started the install on the destination. */
function installRequest(): ?Request
{
    $pair = collect(Http::recorded())
        ->first(fn (array $pair) => str_contains($pair[0]->url(), '/templates/installs') && $pair[0]->method() === 'POST');

    return $pair === null ? null : $pair[0];
}

/** Decode a bearer token's claims without verifying it; the panel signed it. */
function tokenClaims(string $header): array
{
    $token = str_replace('Bearer ', '', $header);
    $parts = explode('.', $token);

    return json_decode(base64_decode(strtr($parts[1], '-_', '+/')), true) ?? [];
}

/**
 * Every failure before the destroy has the same three consequences, so they
 * are asserted the same way rather than written out five times.
 */
dataset('anchor failures', [
    'the export fails' => [
        ['*/api/v1/templates/jobs/*' => fn () => Http::response(anchorJob('job-export', 'failed', ['error' => 'vzdump exited 1']), 200)],
        'vzdump exited 1',
    ],
    'the export names no artifact' => [
        ['*/api/v1/templates/jobs/*' => fn () => Http::response(anchorJob('job-export', 'completed'), 200)],
        'named no artifact',
    ],
    'the destination rejects the hash' => [
        ['*/api/v1/templates/installs/*' => fn () => Http::response(anchorJob('job-install', 'failed', ['error' => 'checksum mismatch for convoy-150']), 200)],
        'checksum mismatch',
    ],
    'the install fails' => [
        ['*/api/v1/templates/installs/*' => fn () => Http::response(anchorJob('job-install', 'failed', ['error' => 'qmrestore exited 2']), 200)],
        'qmrestore exited 2',
    ],
    'the destination guest is not there afterwards' => [
        ['https://anchor-pve2.example.com/api/v1/pve/*/qemu/900/config*' => fn () => Http::response(['data' => []], 200)],
        'no guest at VMID 900',
    ],
    'the destination guest came back the wrong size' => [
        ['https://anchor-pve2.example.com/api/v1/pve/*/qemu/900/config*' => fn () => Http::response(['data' => ['scsi0' => 'local-lvm:vm-900-disk-0,size=8G']], 200)],
        'wrong size',
    ],
    'the export is canceled mid-transfer' => [
        ['*/api/v1/templates/jobs/*' => fn () => Http::response(anchorJob('job-export', 'cancelled'), 200)],
        'canceled',
    ],
    'the install is canceled mid-transfer' => [
        ['*/api/v1/templates/installs/*' => fn () => Http::response(anchorJob('job-install', 'cancelled'), 200)],
        'canceled',
    ],
]);

it('keeps the artifact token out of the reason it stores for a failed install', function (): void {
    $token = 'eyJhbGciOiJIUzI1NiJ9.eyJ0ZW1wbGF0ZSI6eyJhY3Rpb24iOiJmZXRjaCJ9fQ.c2lnbmF0dXJl';
    fakeAnchorMigration(['*/api/v1/templates/installs/*' => Http::response(anchorJob('job-install', 'failed', [
        // What Anchor reports when the download can't connect: the URL, token and all.
        'error' => "error sending request for url (https://anchor-pve1.example.com/api/v1/migrations/artifacts/artifact-1?token={$token})",
    ]), 200)]);

    try {
        $this->action->execute($this->server, $this->target, false);
        $this->fail('The migration should not have finished.');
    } catch (Throwable $exception) {
        // The exception is what lands in the failed job and the log.
        expect($exception->getMessage())->toContain('artifacts/artifact-1')->not->toContain($token);
    }

    $step = $this->server->deployments()->sole()->steps()->where('name', 'install-guest')->sole();

    expect($step->status)->toBe(DeploymentStatus::FAILED)
        ->and($step->error_message)
        ->toBe('Anchor could not install this guest on pve2: error sending request for url (https://anchor-pve1.example.com/api/v1/migrations/artifacts/artifact-1)');
});

it('leaves the source guest alone and frees the destination when', function (array $override, string $reason): void {
    fakeAnchorMigration(array_map(fn (callable $factory) => $factory(), $override));

    // A reallocating migration, so there is a reservation to leak. The
    // destination has no bridge of the source's name, but it has one that can
    // supply replacements, so the server would have been given a new address
    // if this had worked.
    $this->targetBridge->addressBlockGroups()->detach($this->pool->id);
    $this->targetBridge->forceFill(['name' => 'vmbr1'])->save();
    $otherPool = AddressBlockGroup::factory()->create(['name' => 'Rack B /24']);
    $otherBlock = AddressBlock::factory()->for($otherPool, 'addressBlockGroup')->create([
        'base_ip' => '198.51.100.0',
        'gateway' => '198.51.100.1',
        'prefix_length_from' => 24,
        'prefix_length_to' => 32,
    ]);
    $free = Address::factory()->for($otherBlock)->create(['ip' => '198.51.100.20', 'server_id' => null]);
    $this->targetBridge->addressBlockGroups()->attach($otherPool->id);

    try {
        $this->action->execute($this->server, $this->target, true);
        $this->fail('The migration should not have finished.');
    } catch (Throwable $exception) {
        expect($exception->getMessage())->toContain($reason);
    }

    $sequence = anchorCallSequence();

    // The one assertion this whole dataset exists for.
    expect($sequence)->not->toContain('destroy-source');

    expect($this->server->fresh())
        // The row still describes where the guest is, because the guest never
        // went anywhere.
        ->node_id->toBe($this->source->id)
        ->vmid->toBe(150)
        ->lifecycle->toBe(ServerLifecycle::MIGRATION_FAILED);

    expect($this->held->fresh())
        ->server_id->toBe($this->server->id)
        ->state->toBe(AddressState::Assigned);

    // The reservation is not allowed to outlive the attempt.
    expect($free->fresh())
        ->server_id->toBeNull()
        ->state->toBe(AddressState::Available)
        ->state_reason->toBeNull();

    // `source_destroyed_at`, not `verified_at`: the discard case gets past
    // verification and is still rolled back, because the source is still
    // there. That is the line the rollback actually draws.
    expect(ServerMigrationTransfer::firstOrFail())
        ->source_destroyed_at->toBeNull()
        ->rolled_back_at->not->toBeNull();
})->with('anchor failures');

it('restarts a guest it stopped, and leaves a stopped one stopped', function (): void {
    fakeAnchorMigration([
        '*/qemu/*/migrate*' => Http::response(migratePreconditions(['running' => true]), 200),
        '*/api/v1/templates/installs/*' => Http::response(anchorJob('job-install', 'failed', ['error' => 'qmrestore exited 2']), 200),
    ]);

    try {
        $this->action->execute($this->server, $this->target, false);
    } catch (Throwable) {
        // The failure is the point; what it left behind is the assertion.
    }

    $sequence = anchorCallSequence();

    expect($sequence)->toContain('start')
        ->and($sequence)->not->toContain('destroy-source')
        // Whatever the destination started is cleaned up, or the retry finds
        // the VMID taken and there are two guests where there should be one.
        ->and($sequence)->toContain('destroy-destination');
});

it('does not leave a duplicate guest behind when a failed attempt is retried', function (): void {
    // One fake for both attempts, because Http::fake merges rather than
    // replaces: the first install fails, the second one works.
    $attempt = 0;
    fakeAnchorMigration(['*/api/v1/templates/installs/*' => function () use (&$attempt) {
        $attempt++;

        return $attempt === 1
            ? Http::response(anchorJob('job-install', 'failed', ['error' => 'qmrestore exited 2']), 200)
            : Http::response(anchorJob('job-install', 'completed'), 200);
    }]);

    try {
        $this->action->execute($this->server, $this->target, false);
    } catch (Throwable) {
    }

    $this->server->forceFill(['lifecycle' => ServerLifecycle::READY])->save();

    // The retry succeeds, and the guest lands exactly once. It gets the next
    // VMID rather than the first attempt's: the panel never hands one out twice.
    $this->action->execute($this->server->fresh(), $this->target, false);

    expect(anchorCallSequence())->toContain('destroy-source');

    expect($this->server->fresh())
        ->node_id->toBe($this->target->id)
        ->vmid->toBe(901);

    // Two attempts, one guest: the first transfer was rolled back and the
    // second is the one that landed.
    expect(ServerMigrationTransfer::count())->toBe(2)
        ->and(ServerMigrationTransfer::whereNotNull('verified_at')->count())->toBe(1);
});

it('refuses before touching anything when the target has no Anchor', function (): void {
    fakeAnchorMigration();
    $this->target->forceFill(['agent_uuid' => null, 'agent_enrolled_at' => null])->save();

    $candidate = $this->service->plan($this->server->fresh())->candidates[0];

    expect($candidate->disposition)->toBe(MigrationDisposition::Blocked)
        ->and($candidate->blockedReason)->toContain("Anchor isn't installed on pve2.");

    expect(fn () => $this->action->execute($this->server->fresh(), $this->target->fresh(), false))
        ->toThrow(MigrationRefusedException::class);

    expect($this->server->fresh()->lifecycle)->toBe(ServerLifecycle::READY)
        ->and(anchorCallSequence())->toBe([]);
});

it('cannot move a server off a node without Anchor', function (): void {
    fakeAnchorMigration();
    $this->source->forceFill(['agent_uuid' => null, 'agent_enrolled_at' => null])->save();

    // The panel reaches the node's Proxmox API only through its agent, so
    // there is nothing to ask about the guest, let alone move it.
    expect(fn () => $this->service->plan($this->server->fresh()))
        ->toThrow(AgentUnavailableException::class, "Anchor isn't installed on pve1.");

    expect(fn () => $this->action->execute($this->server->fresh(), $this->target->fresh(), false))
        ->toThrow(AgentUnavailableException::class);

    expect($this->server->fresh()->lifecycle)->toBe(ServerLifecycle::READY)
        ->and(Http::recorded())->toBeEmpty();
});

it('refuses when an enrolled Anchor cannot do migrations yet', function (): void {
    fakeAnchorMigration();
    // Enrolled, online, and simply older than this feature. Accepting the
    // install anyway is what turns the migrated guest into a template.
    $this->source->forceFill(['agent_capabilities' => ['console.qemu.vnc', AnchorProtocol::PVE_PROXY_CAPABILITY]])->save();

    $candidate = $this->service->plan($this->server->fresh())->candidates[0];

    expect($candidate->disposition)->toBe(MigrationDisposition::Blocked)
        ->and($candidate->blockedReason)->toContain('too old to export');
});

it('refuses a destination that cannot check the source certificate', function (): void {
    fakeAnchorMigration();
    $this->source->forceFill([
        'agent_public_url' => null,
        'should_verify_tls' => true,
        'tls_ca' => "-----BEGIN CERTIFICATE-----\nMIIB\n-----END CERTIFICATE-----\n",
        'agent_capabilities' => [
            AnchorProtocol::PVE_PROXY_CAPABILITY,
            AnchorMigrationProtocol::EXPORT_CAPABILITY,
            AnchorMigrationProtocol::INSTALL_CAPABILITY,
            AnchorProtocol::TLS_CAPABILITY,
        ],
    ])->save();

    $candidate = $this->service->plan($this->server->fresh())->candidates[0];

    expect($candidate->disposition)->toBe(MigrationDisposition::Blocked)
        ->and($candidate->blockedReason)->toContain('too old to download from');

    $this->target->forceFill(['agent_capabilities' => [
        AnchorProtocol::PVE_PROXY_CAPABILITY,
        AnchorMigrationProtocol::EXPORT_CAPABILITY,
        AnchorMigrationProtocol::INSTALL_CAPABILITY,
        AnchorMigrationProtocol::INSTALL_CA_CAPABILITY,
    ]])->save();

    expect($this->service->plan($this->server->fresh())->candidates[0]->blockedReason)->toBeNull();
});

it('restores the disks onto the one other storage when the destination has none of that name', function (): void {
    fakeAnchorMigration();
    $this->destinationStorage->forceFill(['name' => 'ceph-fast'])->save();

    $preview = $this->service->preview($this->server->fresh(), $this->target->fresh());

    expect($preview->storageId)->toBe($this->destinationStorage->id)
        ->and($preview->changes->storages[0])->from->toBe('local-lvm')->to->toBe($this->destinationStorage->display_name ?? 'ceph-fast');

    $this->action->execute($this->server->fresh(), $this->target->fresh(), false);

    expect(ServerMigrationTransfer::sole()->destination_storage)->toBe('ceph-fast');
});

it('asks for a storage when the destination has several and none of that name', function (): void {
    fakeAnchorMigration();
    $this->destinationStorage->forceFill(['name' => 'ceph-fast'])->save();
    $slow = Storage::factory()->create(['name' => 'ceph-slow', 'cluster_id' => $this->destinationCluster->id]);
    $this->target->storages()->attach($slow);

    $preview = $this->service->preview($this->server->fresh(), $this->target->fresh());

    expect($preview->candidate->disposition)->toBe(MigrationDisposition::Preserve)
        ->and($preview->storageId)->toBeNull()
        ->and($preview->storages)->toHaveCount(2);

    expect(fn () => $this->action->execute($this->server->fresh(), $this->target->fresh(), false))
        ->toThrow(MigrationRefusedException::class, 'Pick one of its other storages.');

    $this->action->execute($this->server->fresh(), $this->target->fresh(), false, storageId: $slow->id);

    expect(ServerMigrationTransfer::sole()->destination_storage)->toBe('ceph-slow');
});

it('refuses when the disposition is blocked', function (): void {
    fakeAnchorMigration();
    // A same-named bridge on the destination that is not attached to the pool.
    // Convoy refuses rather than guessing that two `vmbr0`s are one network.
    $this->targetBridge->addressBlockGroups()->detach($this->pool->id);

    $candidate = $this->service->plan($this->server->fresh())->candidates[0];

    expect($candidate->disposition)->toBe(MigrationDisposition::Blocked);

    expect(fn () => $this->action->execute($this->server->fresh(), $this->target->fresh(), false))
        ->toThrow(MigrationRefusedException::class);

    expect(anchorCallSequence())->toBe([]);
});

it('refuses an LXC guest', function (): void {
    // Every `servers` row is a QEMU guest by construction, so the refusal is
    // Proxmox's: the migrate preflight lives under `/qemu/`, and a container's
    // VMID is not there.
    fakeAnchorMigration(['*/qemu/*/migrate*' => Http::response(['data' => null, 'errors' => ['vmid' => 'no such vm']], 500)]);

    expect(fn () => $this->service->plan($this->server))->toThrow(RequestException::class);

    expect(anchorCallSequence())->not->toContain('export');
});

it('keeps the guest VMID when the destination has it free', function (): void {
    fakeAnchorMigration([
        // `cluster/nextid?vmid=150` answering without an error is PVE saying
        // that VMID is free, so the guest keeps the number it had.
        'https://anchor-pve2.example.com/api/v1/pve/*/cluster/nextid*' => Http::response(['data' => 150], 200),
        'https://anchor-pve2.example.com/api/v1/pve/*/qemu/150/config*' => Http::response(['data' => ['scsi0' => 'local-lvm:vm-150-disk-0,size=32G']], 200),
    ]);

    $this->action->execute($this->server, $this->target, false);

    expect($this->server->fresh()->vmid)->toBe(150)
        ->and(ServerMigrationTransfer::firstOrFail()->destination_vmid)->toBe(150);
});

it('gives the copy another VMID when a storage both nodes use has disks of that number', function (): void {
    fakeAnchorMigration([
        'https://anchor-pve2.example.com/api/v1/pve/*/cluster/nextid*' => Http::response(['data' => 150], 200),
        'https://anchor-pve2.example.com/api/v1/pve/*/storage/local-lvm/content*' => fn (Request $request) => Http::response([
            // The server's own disk, seen through the other node.
            'data' => (int) $request['vmid'] === 150 ? [['volid' => 'local-lvm:150/vm-150-disk-0.qcow2', 'vmid' => 150]] : [],
        ], 200),
    ]);

    $this->action->execute($this->server, $this->target, false);

    expect($this->server->fresh()->vmid)->toBe(151);
});

it('refuses before stopping the guest when the destination cannot answer for its VMIDs or storage', function (string $url, string $reason): void {
    fakeAnchorMigration([
        "https://anchor-pve2.example.com/api/v1/pve/*/{$url}*" => Http::response(['message' => 'cluster not ready - no quorum?'], 500),
    ] + [
        'https://anchor-pve2.example.com/api/v1/pve/*/cluster/nextid*' => Http::response(['data' => 150], 200),
    ]);

    expect(fn () => $this->action->execute($this->server, $this->target, false))
        ->toThrow(MigrationRefusedException::class, $reason);

    expect($this->server->fresh()->lifecycle)->toBe(ServerLifecycle::READY)
        ->and(anchorCallSequence())->not->toContain('export');
})->with([
    'VMIDs' => ['cluster/nextid', "Proxmox on pve2 didn't say which VMIDs are free. Check Proxmox on the node."],
    'storage' => ['storage/local-lvm/content', 'Couldn\'t read what is on "local-lvm" on pve2'],
]);

it('keeps polling through a phase it has never seen', function (): void {
    // `dumping` is the agent's long phase and was added after this panel's
    // enum. An unknown status has to read as "still working": treating it as a
    // failure would abandon an export that is going perfectly well.
    //
    // Driven a poll at a time rather than through the chain, because the sync
    // queue this file runs on turns `release()` into a no-op -- the one place
    // where running the real chain would prove less than driving the job.
    $polls = 0;
    fakeAnchorMigration(['*/api/v1/templates/jobs/*' => function () use (&$polls) {
        $polls++;

        return match ($polls) {
            1 => Http::response(anchorJob('job-export', 'dumping'), 200),
            2 => Http::response(anchorJob('job-export', 'a-phase-from-a-newer-agent'), 200),
            default => Http::response(finishedExport(), 200),
        };
    }]);

    $deployment = $this->server->deployments()->create([
        'type' => DeploymentType::MIGRATE,
        'status' => DeploymentStatus::PENDING,
        'should_start_on_completion' => false,
        'requested_at' => now(),
    ]);

    $transfer = ServerMigrationTransfer::create([
        'deployment_id' => $deployment->id,
        'server_id' => $this->server->id,
        'source_node_id' => $this->source->id,
        'destination_node_id' => $this->target->id,
        'source_vmid' => 150,
        'destination_vmid' => 900,
        'destination_storage' => 'local-lvm',
    ]);

    $step = $deployment->addSteps([[
        'name' => 'export-guest',
        'status' => DeploymentStatus::PENDING,
        'progress_mode' => ProgressMode::DETERMINATE,
    ]])[0];

    $job = new ExportGuestJob($step, $transfer->id);
    $client = app(AnchorMigrationClient::class);

    $job->handle($client, app(MigrationOnbootService::class), app(MediaEjectService::class), app(CutOffExportService::class));
    expect($step->fresh()->status)->toBe(DeploymentStatus::RUNNING);

    $job->handle($client, app(MigrationOnbootService::class), app(MediaEjectService::class), app(CutOffExportService::class));
    expect($step->fresh()->status)->toBe(DeploymentStatus::RUNNING);

    $job->handle($client, app(MigrationOnbootService::class), app(MediaEjectService::class), app(CutOffExportService::class));

    expect($step->fresh()->status)->toBe(DeploymentStatus::COMPLETED)
        ->and($polls)->toBe(3)
        // The export was issued once, however many times it was polled.
        ->and(collect(Http::recorded())->filter(
            fn (array $pair) => str_contains($pair[0]->url(), '/templates/exports'),
        ))->toHaveCount(1)
        ->and($transfer->fresh())
        ->artifact->toBe('artifact-1')
        ->sha256->toBe(str_repeat('a', 64));
});

it('asks the node that actually holds the guest to export it', function (): void {
    // The agent refuses a VMID that is not in its own `qemu-server` directory,
    // so an export addressed to the destination fails rather than quietly
    // dumping the wrong guest.
    fakeAnchorMigration();

    $this->action->execute($this->server, $this->target, false);

    $export = collect(Http::recorded())
        ->first(fn (array $pair) => str_contains($pair[0]->url(), '/templates/exports'));

    $claims = tokenClaims($export[0]->header('Authorization')[0] ?? '');

    expect($export[0]->url())->toStartWith($this->source->agent_public_url)
        ->and($claims['aud'])->toBe($this->source->agent_uuid)
        // `stop` and `zstd` are the agent's own defaults, and the panel sends
        // them anyway: the guest being down for the whole transfer is what
        // makes this correct, and it should be legible on the wire.
        ->and($claims['template'])
        ->toBe(['action' => 'export', 'vmid' => 150, 'mode' => 'stop', 'compress' => 'zstd']);
});

it('exports again when the artifact expired out from under the transfer', function (): void {
    // An artifact has a TTL on the node and does not survive an Anchor
    // restart. The source guest is still sitting there untouched, so the
    // answer is another dump rather than a failed migration.
    $installs = 0;
    fakeAnchorMigration(['*/api/v1/templates/installs/*' => function () use (&$installs) {
        $installs++;

        return $installs === 1
            ? Http::response(anchorJob('job-install', 'failed', ['error' => 'download failed: 404 Not Found']), 200)
            : Http::response(anchorJob('job-install', 'completed'), 200);
    }]);

    $this->action->execute($this->server, $this->target, false);

    expect(array_slice(array_values(array_diff(anchorCallSequence(), ['read-source-config'])), 0, 7))->toBe([
        'export',
        'export-status',
        'install',
        'install-status',
        'export',
        'export-status',
        'install',
    ]);

    expect($this->server->fresh())->node_id->toBe($this->target->id)->vmid->toBe(900);

    expect(ServerMigrationTransfer::firstOrFail())
        ->export_attempts->toBe(2)
        ->source_destroyed_at->not->toBeNull();
});

it('stops re-exporting once the node has lost the artifact twice', function (): void {
    fakeAnchorMigration([
        '*/api/v1/templates/installs/*' => Http::response(
            anchorJob('job-install', 'failed', ['error' => 'download failed: 404 Not Found']),
            200,
        ),
    ]);

    try {
        $this->action->execute($this->server, $this->target, false);
        $this->fail('The migration should not have finished.');
    } catch (Throwable $exception) {
        expect($exception->getMessage())->toContain('re-exporting it did not help');
    }

    expect(ServerMigrationTransfer::firstOrFail())
        ->export_attempts->toBe(ServerMigrationTransfer::MAX_EXPORT_ATTEMPTS)
        ->source_destroyed_at->toBeNull()
        ->rolled_back_at->not->toBeNull();

    expect(anchorCallSequence())->not->toContain('destroy-source');
});

/**
 * The agent's install pipeline exists to import images, and Convoy only offers a
 * guest that reports `template: 1`, so a restore ends with `qm template` unless
 * it is told not to. A migration restores the tenant's own machine: letting that
 * default stand hands them back a guest that cannot be started, after a
 * migration that reported success.
 *
 * The agent defaults the flag to true so every existing import caller stays
 * correct, which is exactly why the panel has to send it explicitly.
 */
it('tells the destination not to turn the migrated guest into a template', function (): void {
    fakeAnchorMigration();

    $this->action->execute($this->server, $this->target, false);

    // The work order travels inside the bearer token's `template` claim, not
    // the body, so this has to read the claim the agent will actually decode.
    Http::assertSent(function ($request) {
        if (! str_contains($request->url(), '/templates/installs') || $request->method() !== 'POST') {
            return false;
        }

        $token = Str::after($request->header('Authorization')[0] ?? '', 'Bearer ');
        $claims = json_decode(
            base64_decode(strtr(explode('.', $token)[1] ?? '', '-_', '+/')) ?: '[]',
            true,
        );

        expect($claims['template'])->toHaveKey('finalize_as_template')
            ->and($claims['template']['finalize_as_template'])->toBeFalse();

        return true;
    });
});

/**
 * Cleanup is not allowed to undo a migration that worked.
 *
 * A live run proved the cost: discard was addressed to a route the agent does
 * not serve, the agent answered 404, and a migration whose destination had
 * already been verified was marked failed -- leaving the guest on both nodes
 * for an operator to reconcile by hand. The archive has a TTL and is swept
 * regardless, so carrying on costs at worst a temporary file.
 */
it('finishes the migration even when the artifact cannot be discarded', function (): void {
    fakeAnchorMigration(
        ['*/artifacts/*' => fn () => Http::response(['error' => 'no such artifact'], 404)],
    );

    $deployment = $this->action->execute($this->server, $this->target, false);

    expect($deployment->steps()->orderBy('sequence')->pluck('status')->all())
        ->not->toContain('failed');

    // The move still happened, and the source guest is still gone.
    expect($this->server->fresh())
        ->node_id->toBe($this->target->id)
        ->lifecycle->not->toBe('migration_failed');
});

/**
 * Proxmox rejects a DELETE that carries a body with "Unexpected content for
 * method 'DELETE'", and the rollback swallows that as a warning -- so a guest
 * left behind by a failed migration was never removed and the same server was
 * stranded on two nodes. Proven against the live API before this was fixed.
 *
 * Driven directly rather than through a migration, because this call only runs
 * during a rollback: the happy path's DELETE is the source destroy, which is a
 * different method on a different client and takes no purge.
 */
it('purges a destroyed guest through the query string, never a body', function (): void {
    Http::fake(['*' => Http::response(['data' => 'UPID:destroy'], 200)]);

    app(ProxmoxMigrationClient::class)
        ->unchecked(UncheckedGuest::MIGRATION_COPY)
        ->destroyGuest($this->target, 900);

    Http::assertSent(function ($request) {
        expect($request->method())->toBe('DELETE')
            ->and($request->url())->toContain('purge=1')
            ->and($request->body())->toBe('');

        return true;
    });
});

/*
 * Past the point of no return.
 *
 * Once the panel has asked the source to delete its copy, that copy may be gone
 * whether or not an answer came back. A QA run lost the source node for half an
 * hour right after it accepted the delete: the step timed out, the rollback
 * deleted the verified copy on the destination, and the guest was on neither
 * node. From the delete on, a migration only goes forward.
 */

/** Advance past the confirmation window, then fail the way a node out of reach does. */
function sourceGoesQuiet(): Closure
{
    return function (): void {
        Carbon::setTestNow(now()->addMinutes(DestroySourceGuestJob::CONFIRM_MINUTES + 1));

        throw new ConnectionException('cURL error 28: Connection timed out after 5000 milliseconds');
    };
}

dataset('a source that goes quiet after the delete is sent', [
    'it accepts the delete, then stops answering' => [fn () => [
        'https://anchor-pve1.example.com/api/v1/pve/*/cluster/resources*' => sourceGoesQuiet(),
    ]],
    'the delete times out on its way there' => [fn () => [
        'https://anchor-pve1.example.com/api/v1/pve/*/qemu/150?*' => sourceGoesQuiet(),
    ]],
    'Proxmox keeps refusing the delete' => [fn () => [
        'https://anchor-pve1.example.com/api/v1/pve/*/qemu/150?*' => function () {
            Carbon::setTestNow(now()->addMinutes(DestroySourceGuestJob::CONFIRM_MINUTES + 1));

            return Http::response(['data' => null], 500, ['Proxmox-Reason' => 'VM is locked (backup)']);
        },
    ]],
]);

it('keeps the verified copy and finishes on the destination when', function (Closure $overrides): void {
    fakeAnchorMigration([
        '*/qemu/*/migrate*' => Http::response(migratePreconditions(['running' => true]), 200),
        ...$overrides(),
    ]);

    $deployment = $this->action->execute($this->server, $this->target, false);

    $sequence = anchorCallSequence();

    // The one assertion this exists for.
    expect($sequence)->not->toContain('destroy-destination')
        // The guest was running, so it is started again, on the destination.
        ->and(array_search('start', $sequence, true))->toBeGreaterThan(array_search('destroy-source', $sequence, true));

    expect($this->server->fresh())
        ->node_id->toBe($this->target->id)
        ->vmid->toBe(900)
        ->lifecycle->toBe(ServerLifecycle::READY)
        ->flag_reason->toBe(ServerFlagReason::MIGRATION_SOURCE_UNCONFIRMED)
        ->flag_properties->toBe(['node' => 'pve1', 'node_id' => $this->source->id, 'vmid' => 150]);

    $steps = $deployment->steps()->get()->keyBy('name');

    expect($steps['destroy-source'])
        ->status->toBe(DeploymentStatus::FAILED)
        ->error_message->toBe("Couldn't confirm that pve1 deleted VMID 150. If it's still on pve1, delete it there.")
        ->and($steps['rebind-network']->status)->toBe(DeploymentStatus::COMPLETED)
        ->and($steps['start-vm']->status)->toBe(DeploymentStatus::COMPLETED)
        ->and($deployment->fresh()->status)->toBe(DeploymentStatus::COMPLETED);

    expect(ServerMigrationTransfer::firstOrFail())
        ->source_destroy_requested_at->not->toBeNull()
        ->source_destroyed_at->toBeNull()
        ->rolled_back_at->toBeNull();

    // A preserving migration: the address went with it.
    expect($this->held->fresh())->server_id->toBe($this->server->id)->state->toBe(AddressState::Assigned);
})->with('a source that goes quiet after the delete is sent');

/** The values `onboot` was set to, as "node:value", in order. */
function onbootWrites(): array
{
    return collect(Http::recorded())
        ->map(fn (array $pair) => $pair[0])
        ->filter(fn (Request $request) => $request->method() === 'PUT' && str_ends_with($request->url(), '/config') && isset($request['onboot']))
        ->map(fn (Request $request) => (str_contains($request->url(), 'pve1') ? 'pve1:' : 'pve2:').$request['onboot'])
        ->values()
        ->all();
}

it('keeps the source from starting with its node until the copy has taken over', function (): void {
    fakeAnchorMigration([
        'https://anchor-pve1.example.com/api/v1/pve/*/qemu/150/config*' => Http::response(guestConfig([
            'onboot' => 1, 'scsi0' => 'local-lvm:vm-150-disk-0,size=32G',
        ]), 200),
    ]);

    $this->action->execute($this->server, $this->target, false);

    expect(onbootWrites())->toBe(['pve1:0', 'pve2:1']);
});

it('does not have the copy start with its node when the migration can still be undone', function (): void {
    fakeAnchorMigration([
        'https://anchor-pve1.example.com/api/v1/pve/*/qemu/150/config*' => Http::response(guestConfig([
            'onboot' => 1, 'scsi0' => 'local-lvm:vm-150-disk-0,size=32G',
        ]), 200),
    ]);
    // Undone after the copy was checked. It would start beside the server when its node restarts.
    ServerMigrationTransfer::updated(fn (ServerMigrationTransfer $transfer) => $transfer->wasChanged('verified_at')
        ? throw new RuntimeException('Out of memory.')
        : null);

    rescue(fn () => $this->action->execute($this->server, $this->target, false), report: false);

    expect(ServerMigrationTransfer::sole()->rolled_back_at)->not->toBeNull()
        ->and(onbootWrites())->toBe(['pve1:0', 'pve1:1']);
});

it('lets the source start with its node again when the migration is undone', function (): void {
    fakeAnchorMigration([
        'https://anchor-pve1.example.com/api/v1/pve/*/qemu/150/config*' => Http::response(guestConfig([
            'onboot' => 1, 'scsi0' => 'local-lvm:vm-150-disk-0,size=32G',
        ]), 200),
        '*/api/v1/templates/installs/*' => Http::response(anchorJob('job-install', 'failed', ['error' => 'qmrestore exited 2']), 200),
    ]);

    try {
        $this->action->execute($this->server, $this->target, false);
    } catch (Throwable) {
    }

    // The guest was off, so it stays off.
    expect(onbootWrites())->toBe(['pve1:0', 'pve1:1'])
        ->and(anchorCallSequence())->not->toContain('start')
        ->and(ServerMigrationTransfer::firstOrFail()->holds_onboot)->toBeFalse();
});

it('keeps a server that Proxmox moves to another network off on both nodes until it has it', function (bool $isMoved, array $writes): void {
    fakeAnchorMigration([
        '*/pve/*/qemu/150/config*' => Http::response(guestConfig([
            'onboot' => 1, 'scsi0' => 'local-lvm:vm-150-disk-0,size=32G', 'net0' => 'virtio=BC:24:11:00:00:01,bridge=vmbr0,firewall=1',
        ])),
        '*/qemu/*/migrate*' => fn (Request $request) => match (true) {
            $request->method() === 'GET' => Http::response(migratePreconditions()),
            $isMoved => Http::response(['data' => 'UPID:migrate']),
            default => Http::response(['data' => null, 'message' => 'no such cluster node'], 500),
        },
    ]);
    joinSourceCluster($this);
    $this->targetBridge->update(['name' => 'vmbr1']);

    rescue(fn () => $this->action->execute($this->server->fresh(), $this->target->fresh(), false), report: false);

    // The guest was off, so it stays off.
    expect(onbootWrites())->toBe($writes)
        ->and(anchorCallSequence())->not->toContain('start')
        ->and($this->server->deployments()->sole()->context['holds_onboot'])->toBeFalse()
        ->and($this->server->fresh()->lifecycle)->toBe($isMoved ? ServerLifecycle::READY : ServerLifecycle::MIGRATION_FAILED);
})->with([
    'moved' => [true, ['pve1:0', 'pve2:1']],
    'refused by Proxmox' => [false, ['pve1:0', 'pve1:1']],
]);

it("refuses to copy a VM that isn't the server's, before anything is stopped", function (): void {
    fakeAnchorMigration(['https://anchor-pve1.example.com/api/v1/pve/*/qemu/150/config*' => Http::response(['data' => [
        'smbios1' => 'uuid='.Str::uuid(), 'scsi0' => 'local-lvm:vm-150-disk-0,size=32G',
    ]], 200)]);

    expect(fn () => $this->action->execute($this->server, $this->target, false))
        ->toThrow(GuestIdentityException::class);

    // For its disk usage, and for the move.
    expect(anchorCallSequence())->toBe(['read-source-config', 'read-source-config'])
        ->and($this->server->deployments()->count())->toBe(0);
});

it('refuses a move from or to a node without quorum before anything is stopped', function (string $node): void {
    fakeAnchorMigration(["https://anchor-{$node}.example.com/api/v1/pve/*/cluster/status" => Http::response(['data' => [
        ['type' => 'cluster', 'name' => 'prod', 'nodes' => 2, 'quorate' => 0],
    ]], 200)]);

    expect(fn () => $this->action->execute($this->server, $this->target, false))
        ->toThrow(NoQuorumException::class);

    expect($this->server->deployments()->count())->toBe(0);

    // The next look at the dialog already knows.
    expect($this->service->plan($this->server->fresh())->candidates[0])
        ->disposition->toBe(MigrationDisposition::Blocked)
        ->blockedReason->toContain("{$node} is cut off from most of its cluster");
})->with(['pve1', 'pve2']);

it('leaves the VM at the destination VMID alone when it belongs to someone else', function (): void {
    fakeAnchorMigration([
        '*/api/v1/templates/installs/*' => Http::response(anchorJob('job-install', 'failed', ['error' => 'VM 900 already exists on node pve2']), 200),
        'https://anchor-pve2.example.com/api/v1/pve/*/qemu/900/config*' => Http::response(['data' => [
            'smbios1' => 'uuid='.Str::uuid(), 'name' => 'mail', 'scsi0' => 'local-lvm:vm-900-disk-0,size=8G',
        ]], 200),
    ]);

    try {
        $this->action->execute($this->server, $this->target, false);
    } catch (Throwable) {
    }

    expect(anchorCallSequence())->toContain('verify-destination')->not->toContain('destroy-destination')
        ->and($this->server->fresh()->lifecycle)->toBe(ServerLifecycle::MIGRATION_FAILED);
});

it('keeps trying to remove a copy Proxmox could not delete', function (): void {
    fakeAnchorMigration(['*/tasks/*/status' => Http::response(taskStatusFixture(['exitstatus' => 'VM is locked (create)']), 200)]);
    [, $transfer] = destroyStep($this);
    $transfer->forceFill(['rolled_back_at' => now()])->save();

    app()->call([new RemoveMigrationCopyJob($transfer->id), 'handle']);
})->throws(RuntimeException::class, 'VM is locked (create)');

it("doesn't remove the copy when the server has no VM on its own node", function (): void {
    // The panel was restored from a backup made during the move, which has finished since.
    fakeAnchorMigration(['https://anchor-pve1.example.com/api/v1/pve/*/qemu/150/config*' => Http::response(
        ['message' => "Configuration file 'nodes/pve1/qemu-server/150.conf' does not exist"], 500,
    )]);
    [, $transfer] = destroyStep($this);
    $transfer->forceFill(['rolled_back_at' => now()])->save();

    app()->call([new RemoveMigrationCopyJob($transfer->id), 'handle']);

    expect(anchorCallSequence())->not->toContain('destroy-destination');
});

it("doesn't remove the copy of a later move that got the same VMID", function (): void {
    Http::fake();
    [, $first] = destroyStep($this);
    $first->forceFill(['rolled_back_at' => now()])->save();
    destroyStep($this);

    app()->call([new RemoveMigrationCopyJob($first->id), 'handle']);

    Http::assertNothingSent();
});

it('restores once more when Anchor restarted and lost the restore', function (): void {
    $polls = 0;
    $hasLeftover = false;
    fakeAnchorMigration(['*/api/v1/templates/installs/*' => function () use (&$polls) {
        return ++$polls === 1
            ? Http::response(['error' => 'no such template job'], 404)
            : Http::response(anchorJob('job-install', 'completed'), 200);
    }, 'https://anchor-pve2.example.com/api/v1/pve/*/qemu/900/config*' => function () use (&$hasLeftover) {
        return $hasLeftover
            ? Http::response(['data' => ['lock' => 'create']])
            : Http::response(['message' => "Configuration file 'nodes/pve2/qemu-server/900.conf' does not exist"], 500);
    }]);
    [, $transfer] = destroyStep($this);
    $transfer->forceFill(['artifact' => 'artifact-1', 'sha256' => str_repeat('a', 64), 'verified_at' => null])->save();
    $step = $transfer->deployment->addSteps([[
        'name' => 'install-guest', 'status' => DeploymentStatus::PENDING, 'progress_mode' => ProgressMode::DETERMINATE,
    ]])->first();
    $job = new InstallMigratedGuestJob($step, $transfer->id);

    app()->call([$job, 'handle']);
    expect($step->fresh()->task_upid)->toBeNull();

    // An older Anchor doesn't remove what the first restore left, so there is nothing to wait for.
    $hasLeftover = true;
    expect(fn () => app()->call([$job, 'handle']))->toThrow(RuntimeException::class, 'left an unfinished copy (VM 900)');

    $transfer->destinationNode->forceFill(['agent_capabilities' => [
        ...$transfer->destinationNode->agent_capabilities, AnchorMigrationProtocol::CLEANUP_CAPABILITY,
    ]])->save();
    expect(fn () => app()->call([$job, 'handle']))->toThrow(AnchorRequestException::class, 'left an unfinished copy (VM 900)');

    $hasLeftover = false;
    app()->call([$job, 'handle']);
    expect($step->fresh()->status)->toBe(DeploymentStatus::COMPLETED)
        ->and($transfer->fresh()->install_attempts)->toBe(2);

    $polls = 0;
    $step->update(['task_upid' => null]);
    app()->call([$job, 'handle']);
})->throws(RuntimeException::class, 'Anchor on pve2 was restarted while it copied the guest.');

/** Reach the source at its own address, with the CA its cluster had when it was enrolled. */
function sourceAtItsOwnAddress(object $test): void
{
    $test->source->forceFill(['agent_public_url' => null, 'tls_ca' => 'the cluster CA'])->save();
    $test->target->forceFill(['agent_capabilities' => [
        ...$test->target->agent_capabilities, AnchorMigrationProtocol::INSTALL_CA_CAPABILITY,
    ]])->save();
}

it('has the destination trust the certificate the source serves now', function (bool $isPublic): void {
    sourceAtItsOwnAddress($this);
    $tries = 0;
    fakeAnchorMigration([
        '*/health' => function () use (&$tries, $isPublic) {
            // The system trust store is tried first.
            if (! $isPublic && ++$tries % 2 === 1) {
                throw new ConnectionException('cURL error 60: SSL certificate problem: unable to get local issuer certificate');
            }

            return Http::response(['status' => 'ok'], 200);
        },
        'https://pve1.example.com:2115/api/v1/pve/*/qemu/150/config*' => Http::response(guestConfig(['scsi0' => 'local-lvm:vm-150-disk-0,size=32G']), 200),
    ]);

    $this->action->execute($this->server->fresh(), $this->target->fresh(), false);

    $install = collect(Http::recorded())->map(fn (array $pair) => $pair[0])
        ->first(fn (Request $request) => $request->method() === 'POST' && str_ends_with($request->url(), '/templates/installs'));
    [, $claims] = explode('.', Str::after($install->header('Authorization')[0], 'Bearer '));

    expect(json_decode(base64_decode(strtr($claims, '-_', '+/')), true)['template']['ca'] ?? null)
        ->toBe($isPublic ? null : 'the cluster CA');
})->with(['a public one' => [true], "the cluster's" => [false]]);

it('sends the CA to a destination that takes a public certificate as well', function (): void {
    sourceAtItsOwnAddress($this);
    $this->target->forceFill(['agent_capabilities' => [
        ...$this->target->agent_capabilities, AnchorMigrationProtocol::INSTALL_PUBLIC_CERTIFICATE_CAPABILITY,
    ]])->save();
    // Answers with a certificate the system trusts.
    fakeAnchorMigration(['*/health' => Http::response(['status' => 'ok'], 200)]);

    expect(app(AnchorMigrationClient::class)->downloadCa($this->source, $this->target))->toBe('the cluster CA');
});

it("refuses a move when the destination couldn't download from the source", function (): void {
    sourceAtItsOwnAddress($this);
    fakeAnchorMigration(['*/health' => fn () => throw new ConnectionException('cURL error 60: SSL certificate problem: certificate has expired')]);

    $this->action->execute($this->server->fresh(), $this->target->fresh(), false);
})->throws(MigrationRefusedException::class, "pve2 couldn't copy the server from pve1: pve1.example.com served a certificate that has expired");

it('ejects a mounted ISO before the copy, and says so before that', function (): void {
    fakeAnchorMigration(['*/pending' => Http::response(['data' => [
        ['key' => 'scsi0', 'value' => 'local-lvm:vm-150-disk-0,size=32G'],
        ['key' => 'ide2', 'value' => 'local-lvm:vm-150-cloudinit,media=cdrom'],
        // Unmounted on the running guest: gone from /config, still in the drive.
        ['key' => 'ide0', 'value' => 'local:iso/alpine.iso,media=cdrom,size=60M', 'delete' => 1],
        ['key' => 'ide1', 'value' => 'none,media=cdrom'],
    ]], 200)]);

    expect($this->service->plan($this->server)->transportsEjectingMedia)->toBe([MigrationTransport::Anchor]);

    $this->action->execute($this->server, $this->target, false);

    $requests = collect(Http::recorded())->map(fn (array $pair) => $pair[0])->values();
    $eject = $requests->search(fn (Request $request) => $request->method() === 'PUT'
        && str_ends_with($request->url(), '/qemu/150/config')
        && $request->data() === ['ide0' => 'none,media=cdrom']);

    expect($eject)->not->toBeFalse()
        ->and($eject)->toBeLessThan($requests->search(fn (Request $request) => str_contains($request->url(), '/templates/exports')));
});

it('gives up the copy when the source was started after it was made', function (): void {
    fakeAnchorMigration([
        'https://anchor-pve1.example.com/api/v1/pve/*/status/current*' => Http::response(['data' => [
            'status' => 'running', 'uptime' => 9, 'cpu' => 0, 'maxmem' => 1024, 'mem' => 0,
        ]], 200),
    ]);

    try {
        $this->action->execute($this->server, $this->target, false);
    } catch (Throwable) {
    }

    expect(anchorCallSequence())->not->toContain('destroy-source')
        ->and($this->server->fresh())
        ->node_id->toBe($this->source->id)
        ->lifecycle->toBe(ServerLifecycle::MIGRATION_FAILED)
        ->and(ServerMigrationTransfer::firstOrFail()->rolled_back_at)->not->toBeNull();
});

/** The last step before the server is moved over, with the source's delete already asked for. */
function destroyStep(object $test): array
{
    $deployment = $test->server->deployments()->create([
        'type' => DeploymentType::MIGRATE,
        'status' => DeploymentStatus::RUNNING,
        'should_start_on_completion' => false,
        'requested_at' => now(),
    ]);
    $step = $deployment->addSteps([[
        'name' => 'destroy-source', 'status' => DeploymentStatus::PENDING, 'progress_mode' => ProgressMode::INDETERMINATE,
    ]])->first();
    $transfer = ServerMigrationTransfer::create([
        'deployment_id' => $deployment->id,
        'server_id' => $test->server->id,
        'source_node_id' => $test->source->id,
        'destination_node_id' => $test->target->id,
        'source_vmid' => 150,
        'destination_vmid' => 900,
        'destination_storage' => 'local-lvm',
        'was_running' => true,
        'verified_at' => now(),
    ]);

    return [$step, $transfer];
}

/** A source whose guest stays put, and whose delete task ends with $exit. */
function sourceKeepsGuest(string $exit): array
{
    return [
        'https://anchor-pve1.example.com/api/v1/pve/*/cluster/resources*' => Http::response(['data' => [
            ['id' => 'qemu/150', 'type' => 'qemu', 'vmid' => 150, 'node' => 'pve1', 'name' => 'web', 'status' => 'stopped'],
        ]], 200),
        'https://anchor-pve1.example.com/api/v1/pve/*/tasks/*/status' => Http::response(taskStatusFixture(['exitstatus' => $exit]), 200),
    ];
}

it('sends the delete again when the task ended and the guest is still there', function (): void {
    fakeAnchorMigration(sourceKeepsGuest('unexpected status'));
    [$step, $transfer] = destroyStep($this);
    $job = new DestroySourceGuestJob($step, $transfer->id);

    app()->call([$job, 'handle']);
    app()->call([$job, 'handle']);

    expect(array_count_values(anchorCallSequence())['destroy-source'])->toBe(2)
        ->and($step->fresh()->status)->toBe(DeploymentStatus::RUNNING);

    // Not a refusal, so it has the whole window.
    Carbon::setTestNow(now()->addMinutes(DestroySourceGuestJob::REFUSED_MINUTES + 1));
    app()->call([$job, 'handle']);

    expect($step->fresh()->status)->toBe(DeploymentStatus::RUNNING);
});

it('hands the server over after a minute when Proxmox refuses the delete', function (): void {
    fakeAnchorMigration(sourceKeepsGuest("can't remove VM 150 - protection mode enabled"));
    [$step, $transfer] = destroyStep($this);
    $job = new DestroySourceGuestJob($step, $transfer->id);

    app()->call([$job, 'handle']);
    Carbon::setTestNow(now()->addMinutes(DestroySourceGuestJob::REFUSED_MINUTES));
    app()->call([$job, 'handle']);

    expect($step->fresh())
        ->status->toBe(DeploymentStatus::FAILED)
        ->error_message->toBe("pve1 didn't delete VMID 150: can't remove VM 150 - protection mode enabled. Delete it there.")
        ->and($this->server->fresh()->flag_reason)->toBe(ServerFlagReason::MIGRATION_SOURCE_UNCONFIRMED);
});

it('finishes the move from the catch when the queue gives up on the delete', function (): void {
    fakeAnchorMigration(['*/qemu/*/migrate*' => Http::response(migratePreconditions(['running' => true]), 200)]);

    // The worker dies right after the request is recorded: the job fails the
    // way the queue fails it once its time is up, and the chain's catch runs.
    $died = false;
    ServerMigrationTransfer::updated(function (ServerMigrationTransfer $transfer) use (&$died): void {
        if (! $died && $transfer->wasChanged('source_destroy_requested_at')) {
            $died = true;

            throw new RuntimeException('The worker was killed.');
        }
    });

    try {
        $this->action->execute($this->server, $this->target, false);
    } catch (RuntimeException $exception) {
        expect($exception->getMessage())->toBe('The worker was killed.');
    }

    expect(anchorCallSequence())->not->toContain('destroy-destination')
        ->and(anchorCallSequence())->toContain('start');

    expect($this->server->fresh())
        ->node_id->toBe($this->target->id)
        ->vmid->toBe(900)
        ->lifecycle->toBe(ServerLifecycle::READY)
        ->flag_reason->toBe(ServerFlagReason::MIGRATION_SOURCE_UNCONFIRMED);

    expect(ServerMigrationTransfer::firstOrFail()->rolled_back_at)->toBeNull();
});

/** A target whose only bridge fronts another network, with one free address on it. */
function anotherNetwork(object $test): Address
{
    $pool = AddressBlockGroup::factory()->create(['name' => 'Rack B /24']);
    $block = AddressBlock::factory()->for($pool, 'addressBlockGroup')->create([
        'base_ip' => '198.51.100.0', 'gateway' => '198.51.100.1', 'prefix_length_from' => 24, 'prefix_length_to' => 32,
    ]);
    $test->targetBridge->update(['name' => 'vmbr1']);
    $test->targetBridge->addressBlockGroups()->sync([$pool->id]);

    return Address::factory()->for($block)->create(['ip' => '198.51.100.20', 'server_id' => null]);
}

it('finishes the move on the destination when the row could not be moved there', function (): void {
    fakeAnchorMigration([
        '*/qemu/*/migrate*' => Http::response(migratePreconditions(['running' => true]), 200),
        '*/firewall/ipset*' => Http::response(['data' => []]),
    ]);
    $free = anotherNetwork($this);
    Queue::fake([FinishMigrationJob::class]);

    $failed = false;
    Server::updating(function (Server $server) use (&$failed): void {
        if (! $failed && $server->isDirty('node_id')) {
            $failed = true;

            throw new RuntimeException('The database went away.');
        }
    });

    expect(fn () => $this->action->execute($this->server, $this->target, true))->toThrow('The database went away.');

    // The old VM is gone, so the move goes on and keeps what it reserved.
    $deployment = $this->server->deployments()->sole();
    $rebind = $deployment->steps()->where('name', 'rebind-network')->sole();
    expect($this->server->fresh())->node_id->toBe($this->source->id)->lifecycle->toBe(ServerLifecycle::MIGRATING)
        ->and($rebind->status)->toBe(DeploymentStatus::FAILED)
        ->and($free->fresh()->state)->toBe(AddressState::Reserved);
    Queue::assertPushed(FinishMigrationJob::class, fn (FinishMigrationJob $job) => $job->delay !== null);

    app()->call([new FinishMigrationJob(ServerMigrationTransfer::sole()->deployment_id), 'handle']);

    expect($this->server->fresh())
        ->node_id->toBe($this->target->id)
        ->vmid->toBe(900)
        ->network_interface_id->toBe($this->targetBridge->id)
        ->primary_ipv4_address_id->toBe($free->id)
        ->lifecycle->toBe(ServerLifecycle::READY)
        ->flag_reason->toBeNull()
        ->and($free->fresh())->state->toBe(AddressState::Assigned)->server_id->toBe($this->server->id)
        ->and($this->held->fresh())->state->toBe(AddressState::Available)->server_id->toBeNull()
        ->and($rebind->fresh())->status->toBe(DeploymentStatus::COMPLETED)->error_message->toBeNull()
        ->and($deployment->fresh()->status)->toBe(DeploymentStatus::COMPLETED)
        ->and(array_count_values(anchorCallSequence())['start'])->toBe(1);
});

it('connects the guest to its bridge when that failed the first time', function (): void {
    $writes = [];
    fakeAnchorMigration(['https://anchor-pve2.example.com/api/v1/pve/*/qemu/900/config*' => function (Request $request) use (&$writes) {
        if ($request->method() === 'GET') {
            return Http::response(guestConfig(['scsi0' => 'local-lvm:vm-150-disk-0,size=32G', 'net0' => 'virtio=BC:24:11:00:00:01,bridge=vmbr0,firewall=1']));
        }

        // The row is on the destination by now, so only the guest is behind.
        if (isset($request->data()['net0'])) {
            $writes[] = $request->data()['net0'];
        }

        return count($writes) === 1
            ? Http::response(['errors' => ['net0' => 'invalid format']], 400)
            : Http::response(['data' => null]);
    }]);
    $this->targetBridge->update(['name' => 'vmbr1']);

    try {
        $this->action->execute($this->server, $this->target, false);
    } catch (RequestException) {
    }

    expect($writes)->toHaveCount(2)
        ->and($writes[1])->toContain('bridge=vmbr1')
        ->and($this->server->fresh())
        ->node_id->toBe($this->target->id)
        ->lifecycle->toBe(ServerLifecycle::READY)
        ->and($this->server->deployments()->sole()->status)->toBe(DeploymentStatus::COMPLETED);
});

it('gives up on a move it could not finish either, and frees what was reserved', function (): void {
    Webhook::create(['url' => 'https://hooks.example.test', 'events' => ['server.move_failed'], 'secret' => Webhook::generateSecret()]);
    fakeAnchorMigration(['*/firewall/ipset*' => Http::response(['data' => []])]);
    $free = anotherNetwork($this);
    Server::updating(fn (Server $server) => $server->isDirty('node_id') ? throw new RuntimeException('The database went away.') : null);

    expect(fn () => $this->action->execute($this->server, $this->target, true))->toThrow('The database went away.');

    expect($this->server->fresh()->lifecycle)->toBe(ServerLifecycle::MIGRATION_FAILED)
        ->and($this->server->deployments()->sole()->status)->toBe(DeploymentStatus::FAILED)
        ->and($free->fresh()->state)->toBe(AddressState::Available)
        ->and(WebhookDelivery::query()->sole()->payload['data']['deployment'])
        ->failed_step->toBe('rebind-network')
        ->error_message->toBe('The database went away.');

    // Convoy still has it on the node it left, which has no VM of it to go back to.
    $path = "/api/admin/servers/{$this->server->uuid}";
    $this->actingAs(admin())->deleteJson("{$path}/migration/failure")->assertConflict()->assertJsonPath('code', 'migration_unfinished');
    $this->postJson("{$path}/power", ['command' => 'start'])->assertConflict()->assertJsonPath('code', 'network_pending');
    $this->getJson("{$path}/migration")->assertConflict()->assertJsonPath('code', 'network_pending');

    // Its VM isn't gone, and a backup would make a second one.
    $this->getJson($path)->assertOk()->assertJsonPath('data.is_switch_pending', true);
    app(ServerPlacementService::class)->settleMissingGuests($this->source, null, collect());
    expect($this->server->fresh()->flag_reason)->toBeNull();
    $backup = Backup::factory()->create(['server_id' => $this->server->id]);
    $this->postJson("/api/client/v1/servers/{$this->server->uuid}/backups/{$backup->uuid}/restore")
        ->assertConflict()->assertJsonPath('code', 'migration_unfinished');

    // Tried again, it takes another address.
    Server::flushEventListeners();
    $this->postJson("{$path}/migration/resume")->assertCreated();

    expect($this->server->fresh())->node_id->toBe($this->target->id)->lifecycle->toBe(ServerLifecycle::READY)
        ->and($free->fresh())->state->toBe(AddressState::Assigned)->server_id->toBe($this->server->id)
        ->and($this->held->fresh())->state->toBe(AddressState::Available);
});

/*
 * Once the old VM is gone, the server belongs to its new node, whatever happens
 * to the steps that are left.
 */
describe('a move whose new node stops answering after the old VM is gone', function (): void {
    beforeEach(function (): void {
        $this->isAway = false;
        $this->net0 = 'virtio=BC:24:11:00:00:01,bridge=vmbr0,firewall=1';
        $this->written = [];
        $this->starts = 0;
        $this->startResult = 'OK';

        $target = 'https://anchor-pve2.example.com/';
        $config = fn (Request $request) => $request->method() === 'GET'
            ? Http::response(guestConfig(['scsi0' => 'local-lvm:vm-150-disk-0,size=32G', 'net0' => $this->net0, 'onboot' => 0, 'ide2' => 'local-lvm:vm-900-cloudinit,media=cdrom']))
            : tap(Http::response(['data' => null]), fn () => $this->written[] = $request->data());

        $this->fakeMove = fn () => fakeAnchorMigration([
            $target.'*' => fn () => $this->isAway ? throw new ConnectionException('Connection refused') : null,
            $target.'api/v1/pve/*/status/start' => function () {
                $this->starts++;

                return Http::response(['data' => 'UPID:start']);
            },
            $target.'api/v1/pve/*/tasks/UPID*start/status' => fn () => Http::response(taskStatusFixture(['exitstatus' => $this->startResult])),
            $target.'api/v1/pve/*/qemu/900/config*' => $config,
            $target.'api/v1/pve/*/qemu/150/config*' => $config,
            'https://anchor-pve3.example.com/api/v1/pve/*/qemu/150/config*' => $config,
            'https://anchor-pve1.example.com/api/v1/pve/*/qemu/150/config*' => Http::response(guestConfig([
                'onboot' => 1, 'scsi0' => 'local-lvm:vm-150-disk-0,size=32G', 'net0' => $this->net0,
            ])),
            '*/qemu/*/migrate*' => fn (Request $request) => Http::response(
                $request->method() === 'GET' ? migratePreconditions(['running' => true]) : ['data' => 'UPID:migrate'],
            ),
            '*/firewall/ipset*' => Http::response(['data' => []]),
        ]);

        // Away from when the step before the network is done.
        DeploymentStep::updated(function (DeploymentStep $step): void {
            if (in_array($step->name, ['destroy-source', 'migrate-vm'], true) && $step->status === DeploymentStatus::COMPLETED) {
                $this->isAway = $this->goesAway ?? true;
            }
        });

        $this->move = function (bool $getsAddresses = true): void {
            try {
                $this->action->execute($this->server->fresh(), $this->target->fresh(), $getsAddresses);
            } catch (Throwable) {
            }

            $this->server->refresh();
        };
        $this->path = "/api/admin/servers/{$this->server->uuid}";
    });

    it('keeps the server off until its network is written, and goes on when somebody tries again', function (bool $isCluster): void {
        ($this->fakeMove)();
        $free = anotherNetwork($this);

        if ($isCluster) {
            joinSourceCluster($this);
        }

        ($this->move)();
        $deployment = $this->server->deployments()->sole();

        // Convoy has moved it, and the VM knows nothing of that.
        expect($this->server)
            ->node_id->toBe($this->target->id)
            ->primary_ipv4_address_id->toBe($free->id)
            ->lifecycle->toBe(ServerLifecycle::MIGRATION_FAILED)
            ->isNetworkPending()->toBeTrue()
            ->and($deployment->status)->toBe(DeploymentStatus::FAILED)
            ->and($this->written)->toBe([])
            // Off on both nodes, or the new one would start it when it's back.
            ->and(onbootWrites())->toBe(['pve1:0']);

        $this->isAway = false;
        $this->actingAs(admin());
        $refused = "Convoy couldn't write this server's network settings after it was moved, so it can't be started. An administrator can try again on the server's page.";
        $this->getJson("{$this->path}/deployment")->assertJsonPath('data.is_resumable', true);

        foreach ([ServerLifecycle::MIGRATION_FAILED, ServerLifecycle::READY] as $lifecycle) {
            expect($this->server->fresh()->lifecycle)->toBe($lifecycle);
            $this->getJson($this->path)->assertJsonPath('data.is_network_pending', true);
            $this->postJson("{$this->path}/power", ['command' => 'start'])
                ->assertStatus(409)->assertJsonPath('code', 'network_pending')->assertJsonPath('message', $refused);
            $this->getJson("{$this->path}/migration")->assertStatus(409)->assertJsonPath('code', 'network_pending');

            if ($lifecycle === ServerLifecycle::MIGRATION_FAILED) {
                $this->deleteJson("{$this->path}/migration/failure")->assertNoContent();
            }
        }

        $this->actingAs($this->server->user)
            ->postJson("/api/client/v1/servers/{$this->server->uuid}/power", ['command' => 'start'])
            ->assertStatus(409)->assertJsonPath('message', "This server can't be started right now. Contact your provider.");
        expect($this->starts)->toBe(0);

        $this->actingAs(admin())->postJson("{$this->path}/migration/resume")->assertCreated()->assertJsonPath('data.id', $deployment->id);

        expect($this->server->fresh())
            ->lifecycle->toBe(ServerLifecycle::READY)
            ->isNetworkPending()->toBeFalse()
            ->and($deployment->fresh()->status)->toBe(DeploymentStatus::COMPLETED)
            ->and($deployment->steps()->pluck('status')->unique()->all())->toBe([DeploymentStatus::COMPLETED])
            ->and($this->starts)->toBe(1)
            ->and(onbootWrites())->toBe(['pve1:0', 'pve2:1'])
            ->and(collect($this->written)->pluck('net0')->filter()->sole())->toContain('bridge=vmbr1')
            ->and(collect($this->written)->pluck('ipconfig0')->filter()->sole())->toContain('198.51.100.20')
            // cloud-init would set it up again as a new machine.
            ->and(collect($this->written)->pluck('cicustom')->filter()->sole())->toStartWith('vendor=')
            ->and(array_key_last($this->written))->toBe(collect($this->written)->search(fn (array $write) => isset($write['onboot'])))
            ->and(AuditLog::query()->where('event', AuditEvent::ADMIN_SERVER_MIGRATION_RESUMED)->count())->toBe(1);

        $this->postJson("{$this->path}/migration/resume")->assertStatus(409)->assertJsonPath('code', 'nothing_to_resume');
    })->with(['between two clusters' => false, 'in a cluster' => true]);

    it('leaves the server where Proxmox has moved it since', function (): void {
        ($this->fakeMove)();
        anotherNetwork($this);
        joinSourceCluster($this);
        ($this->move)();

        // High availability starts it on the node that is left, which the next poll sees.
        $third = Node::factory()->create(['name' => 'pve3', 'cluster_id' => $this->target->cluster_id, ...anchorColumns('pve3')]);
        $third->storages()->attach($this->target->storages()->pluck('storages.id'));
        $bridge = NetworkInterface::create(['node_id' => $third->id, 'name' => 'vmbr1']);
        $this->server->update(['node_id' => $third->id, 'network_interface_id' => $bridge->id]);

        // The node it was to move to is still away.
        $this->actingAs(admin())->postJson("{$this->path}/migration/resume")->assertCreated();

        expect($this->server->fresh())
            ->node_id->toBe($third->id)
            ->network_interface_id->toBe($bridge->id)
            ->lifecycle->toBe(ServerLifecycle::READY)
            ->and(collect($this->written)->pluck('net0')->filter()->sole())->toContain('bridge=vmbr1');
    });

    it('goes on by itself when the node is back within the hour', function (): void {
        ($this->fakeMove)();
        anotherNetwork($this);
        Queue::fake([CommitServerMigrationJob::class]);
        ($this->move)();

        /** @var CommitServerMigrationJob $job */
        $job = Queue::pushed(CommitServerMigrationJob::class)->sole();
        $job->withFakeQueueInteractions();
        $attempt = function () use ($job): void {
            $handle = fn () => app()->call([$job, 'handle']);
            $middleware = collect($job->middleware())->first(fn (object $middleware) => $middleware instanceof GiveUpOnFailure);

            rescue(fn () => $middleware->handle($job, $handle), report: false);
        };

        $this->isAway = true;
        $attempt();
        $this->travel(59)->minutes();
        $attempt();
        $job->assertNotFailed();
        expect($job->retryUntil()->isAfter(now()->addHour()))->toBeTrue()
            ->and($this->server->fresh())->lifecycle->toBe(ServerLifecycle::MIGRATING)->isNetworkPending()->toBeTrue();

        $this->isAway = false;
        $attempt();
        expect($this->server->fresh()->isNetworkPending())->toBeFalse()
            ->and($job->step->fresh()->status)->toBe(DeploymentStatus::COMPLETED);
    });

    it('writes only the bridge of a server that keeps its addresses', function (): void {
        ($this->fakeMove)();
        $this->targetBridge->update(['name' => 'vmbr1']);
        ($this->move)(false);

        expect($this->server)->isNetworkPending()->toBeTrue()->lifecycle->toBe(ServerLifecycle::MIGRATION_FAILED);

        $this->isAway = false;
        $this->actingAs(admin())->postJson("{$this->path}/migration/resume")->assertCreated();

        expect($this->written)->toHaveCount(2)
            ->and($this->written[0]['net0'])->toContain('bridge=vmbr1')
            ->and($this->written[1])->toMatchArray(['onboot' => 1])
            ->and($this->starts)->toBe(1);
    });

    it('lets the server start by itself or by hand when only the start failed', function (): void {
        ($this->fakeMove)();
        anotherNetwork($this);
        $this->goesAway = false;
        $this->startResult = "storage 'nas' is not online";
        ($this->move)();

        // Convoy sends a second start by itself.
        expect($this->server)->lifecycle->toBe(ServerLifecycle::MIGRATION_FAILED)->isNetworkPending()->toBeFalse()
            ->and($this->starts)->toBe(2)
            ->and($this->server->deployments()->sole()->steps()->where('name', 'start-vm')->sole()->error_message)
            ->toContain("storage 'nas' is not online");

        $this->startResult = 'OK';
        $starts = $this->starts;
        $this->actingAs(admin())->postJson("{$this->path}/migration/resume")->assertCreated();

        expect($this->starts)->toBe($starts + 1)
            ->and($this->server->fresh()->lifecycle)->toBe(ServerLifecycle::READY);
    });

    it('has nothing left to try again for a server that starts and was dismissed', function (): void {
        ($this->fakeMove)();
        anotherNetwork($this);
        $this->goesAway = false;
        $this->startResult = 'timeout';
        ($this->move)();

        $this->actingAs(admin())->deleteJson("{$this->path}/migration/failure")->assertNoContent();
        $this->getJson("{$this->path}/deployment")->assertJsonPath('data.is_resumable', false);
        $this->postJson("{$this->path}/migration/resume")->assertStatus(409)->assertJsonPath('code', 'nothing_to_resume');
        $this->startResult = 'OK';
        $this->postJson("{$this->path}/power", ['command' => 'start'])->assertNoContent();
    });
});

/*
 * Upgrading doesn't empty the queue, so the chain of the version before goes on
 * in this one. The fixture has a move of each kind and the restart after one,
 * serialized by the code of v6.0.0-alpha.8, with these IDs.
 */
describe('a move that the version before queued', function (): void {
    beforeEach(function (): void {
        $this->queued = function (string $kind, array $steps, ?Closure $prepare = null): object {
            $payload = json_decode(file_get_contents(base_path('tests/Fixtures/Jobs/migrations-v6.0.0-alpha.8.json')), true)[$kind];

            $this->targetBridge->delete();
            $this->targetBridge = NetworkInterface::forceCreate(['id' => 800012, 'node_id' => $this->target->id, 'name' => 'vmbr0']);
            $this->targetBridge->addressBlockGroups()->attach($this->pool->id);

            $this->server->update(['lifecycle' => ServerLifecycle::MIGRATING]);
            $this->deployment = $this->server->deployments()->forceCreate([
                'id' => 800001,
                'server_id' => $this->server->id,
                'type' => DeploymentType::MIGRATE,
                'status' => DeploymentStatus::PENDING,
                'should_start_on_completion' => false,
                'requested_at' => now(),
            ]);

            foreach ($steps as $index => $name) {
                $this->deployment->steps()->forceCreate([
                    'id' => 800001 + $index,
                    'deployment_id' => 800001,
                    'name' => $name,
                    'sequence' => $index + 1,
                    'status' => DeploymentStatus::PENDING,
                    'progress_mode' => ProgressMode::INDETERMINATE,
                ]);
            }

            $prepare?->__invoke();

            // Closures are signed with the APP_KEY.
            SerializableClosure::setSecretKey(str_repeat('k', 32));
            $job = unserialize(strtr($payload, $kind === 'restart' ? ['i:800011;' => "i:{$this->source->id};"] : []));

            if ($kind !== 'restart') {
                $job->chained = array_map(fn (string $next) => strtr($next, ['i:800011;' => "i:{$this->target->id};"]), $job->chained);
            }

            return $job;
        };
        $this->queuedCopy = function (): object {
            $this->destinationStorage->delete();
            $this->destinationStorage = Storage::factory()->create([
                'id' => 800013, 'name' => 'local-lvm', 'cluster_id' => $this->destinationCluster->id,
            ]);
            $this->target->storages()->attach($this->destinationStorage);

            return ($this->queued)('anchor', [
                'stop-vm', 'export-guest', 'install-guest', 'verify-guest', 'discard-artifact', 'destroy-source', 'rebind-network', 'start-vm',
            ], fn () => ServerMigrationTransfer::forceCreate([
                'id' => 800001,
                'deployment_id' => 800001,
                'server_id' => $this->server->id,
                'source_node_id' => $this->source->id,
                'destination_node_id' => $this->target->id,
                'source_vmid' => 150,
                'destination_vmid' => 900,
                'destination_storage' => 'local-lvm',
                'was_running' => true,
            ]));
        };
    });

    it('is finished when Anchor copies the server', function (): void {
        fakeAnchorMigration();

        dispatch(($this->queuedCopy)());

        expect($this->deployment->fresh()->status)->toBe(DeploymentStatus::COMPLETED)
            ->and($this->deployment->steps()->pluck('status')->unique()->all())->toBe([DeploymentStatus::COMPLETED])
            ->and($this->server->fresh())
            ->node_id->toBe($this->target->id)
            ->vmid->toBe(900)
            ->storage_id->toBe(800013)
            ->network_interface_id->toBe(800012)
            ->lifecycle->toBe(ServerLifecycle::READY);
    });

    it('is finished when Proxmox moves the server', function (): void {
        fakeAnchorMigration(['*/qemu/*/migrate*' => fn (Request $request) => Http::response(
            $request->method() === 'GET' ? migratePreconditions() : ['data' => 'UPID:migrate'],
        )]);
        joinSourceCluster($this);

        dispatch(($this->queued)('cluster', ['stop-vm', 'migrate-vm', 'rebind-network', 'start-vm']));

        expect($this->deployment->fresh()->status)->toBe(DeploymentStatus::COMPLETED)
            ->and($this->deployment->steps()->pluck('status')->unique()->all())->toBe([DeploymentStatus::COMPLETED])
            ->and($this->server->fresh())
            ->node_id->toBe($this->target->id)
            ->vmid->toBe(150)
            ->network_interface_id->toBe(800012)
            ->lifecycle->toBe(ServerLifecycle::READY);
    });

    // Its catch is code of that version, which calls into this one.
    it('is finished from its own catch when the queue gives up on the delete', function (): void {
        fakeAnchorMigration();
        $job = ($this->queuedCopy)();
        $died = false;
        ServerMigrationTransfer::updated(function (ServerMigrationTransfer $transfer) use (&$died): void {
            if (! $died && $transfer->wasChanged('source_destroy_requested_at')) {
                $died = true;

                throw new RuntimeException('The worker was killed.');
            }
        });

        expect(fn () => dispatch($job))->toThrow('The worker was killed.');

        expect($this->server->fresh())
            ->node_id->toBe($this->target->id)
            ->vmid->toBe(900)
            ->lifecycle->toBe(ServerLifecycle::READY)
            ->flag_reason->toBe(ServerFlagReason::MIGRATION_SOURCE_UNCONFIRMED);
    });

    it('can be tried again when the new node went away before the network was written', function (string $kind): void {
        $target = 'https://anchor-pve2.example.com/';
        $isAway = false;
        $written = [];
        fakeAnchorMigration([
            $target.'*' => function () use (&$isAway) {
                return $isAway ? throw new ConnectionException('Connection refused') : null;
            },
            $target.'api/v1/pve/*/qemu/*/config*' => function (Request $request) use (&$written) {
                if ($request->method() === 'PUT') {
                    $written[] = $request->data();
                }

                return Http::response(guestConfig(['scsi0' => 'local-lvm:vm-900-disk-0,size=32G', 'net0' => 'virtio=BC:24:11:00:00:01,bridge=vmbr1']));
            },
            '*/qemu/*/migrate*' => fn (Request $request) => Http::response(
                $request->method() === 'GET' ? migratePreconditions() : ['data' => 'UPID:migrate'],
            ),
            '*/firewall/ipset*' => Http::response(['data' => []]),
        ]);

        if ($kind === 'cluster') {
            joinSourceCluster($this);
            $job = ($this->queued)('cluster', ['stop-vm', 'migrate-vm', 'rebind-network', 'start-vm']);
        } else {
            $job = ($this->queuedCopy)();
        }

        // One that gives the server other addresses.
        $job->chained = array_map(fn (string $next) => str_replace(
            'E:46:"App\Enums\Server\MigrationDisposition:Preserve"', 'E:48:"App\Enums\Server\MigrationDisposition:Reallocate"', $next,
        ), $job->chained);
        DeploymentStep::updated(function (DeploymentStep $step) use (&$isAway): void {
            if (in_array($step->name, ['destroy-source', 'migrate-vm'], true) && $step->status === DeploymentStatus::COMPLETED) {
                $isAway = true;
            }
        });

        rescue(function () use ($job): void {
            dispatch($job);
        }, report: false);

        expect($this->server->fresh())
            ->node_id->toBe($this->target->id)
            ->lifecycle->toBe(ServerLifecycle::MIGRATION_FAILED)
            ->isNetworkPending()->toBeTrue()
            ->and($written)->toBe([]);

        $isAway = false;
        $path = "/api/admin/servers/{$this->server->uuid}";
        $this->actingAs(admin())->getJson("{$path}/deployment")->assertJsonPath('data.is_resumable', true);
        $this->postJson("{$path}/migration/resume")->assertCreated();

        expect($this->server->fresh())
            ->node_id->toBe($this->target->id)
            ->lifecycle->toBe(ServerLifecycle::READY)
            ->isNetworkPending()->toBeFalse()
            ->and($this->deployment->fresh()->status)->toBe(DeploymentStatus::COMPLETED)
            ->and(collect($written)->pluck('net0')->filter()->sole())->toContain('bridge=vmbr0')
            ->and(anchorCallSequence())->toContain('start');
    })->with(['anchor', 'cluster']);

    it('only has to be started when its network was written in another way', function (string $kind): void {
        fakeAnchorMigration();
        Queue::fake([FinishMigrationJob::class]);
        $kind === 'cluster'
            ? ($this->queued)('cluster', ['stop-vm', 'migrate-vm', 'rebind-network', 'start-vm'])
            : ($this->queuedCopy)();
        ServerMigrationTransfer::query()->update(['verified_at' => now(), 'source_destroy_requested_at' => now(), 'source_destroyed_at' => now()]);
        $this->deployment->steps()->whereNotIn('name', ['rebind-network', 'start-vm'])->update(['status' => DeploymentStatus::COMPLETED]);
        $this->deployment->fail();
        $this->server->update([
            'node_id' => $this->target->id, 'vmid' => 900, 'network_interface_id' => $this->targetBridge->id,
            'lifecycle' => ServerLifecycle::MIGRATION_FAILED,
            'pending_network' => ['deployment_id' => $this->deployment->id, 'changes_addresses' => false, 'starts_on_boot' => false],
        ]);

        $this->actingAs(admin())->postJson("/api/admin/servers/{$this->server->uuid}/migration/resume")->assertCreated();
        // Such as by a change of its addresses.
        $this->server->update(['pending_network' => null]);
        app()->call([new FinishMigrationJob($this->deployment->id), 'handle']);

        expect($this->server->fresh())
            ->node_id->toBe($this->target->id)
            ->lifecycle->toBe(ServerLifecycle::READY)
            ->and($this->deployment->fresh()->status)->toBe(DeploymentStatus::COMPLETED)
            ->and(anchorCallSequence())->toContain('start');
    })->with(['anchor', 'cluster']);

    it('has its server started again when it was undone', function (): void {
        fakeAnchorMigration();
        $job = ($this->queued)('restart', ['stop-vm']);
        $this->deployment->fail();

        dispatch($job);

        expect(anchorCallSequence())->toContain('start');
    });
});

it('undoes nothing once the source has been asked to delete its copy', function (): void {
    Http::fake();

    // A reservation, so there is something a rollback would hand back.
    $reserved = Address::factory()->for($this->block)->create([
        'ip' => '192.0.2.20',
        'state' => AddressState::Reserved,
        'state_reason' => AddressStateReason::Migration,
    ]);

    $deployment = $this->server->deployments()->create([
        'type' => DeploymentType::MIGRATE,
        'status' => DeploymentStatus::RUNNING,
        'should_start_on_completion' => false,
        'requested_at' => now(),
    ]);

    $transfer = ServerMigrationTransfer::create([
        'deployment_id' => $deployment->id,
        'server_id' => $this->server->id,
        'source_node_id' => $this->source->id,
        'destination_node_id' => $this->target->id,
        'source_vmid' => 150,
        'destination_vmid' => 900,
        'destination_storage' => 'local-lvm',
        'install_job_id' => 'job-install',
        'was_running' => true,
        'verified_at' => now(),
        'source_destroy_requested_at' => now(),
    ]);

    app(AnchorMigrationRollbackService::class)->rollback($transfer, [$reserved->id]);

    // No cancel, no destroy, no start: nothing at all went to either node.
    Http::assertNothingSent();

    expect($transfer->fresh()->rolled_back_at)->toBeNull()
        ->and($reserved->fresh()->state)->toBe(AddressState::Reserved);
});

it('still rolls back when the chain fails before the delete is asked for', function (): void {
    // Verified, then the step that destroys the source never got to send
    // anything: the source is untouched, so going back is still right.
    fakeAnchorMigration();

    ServerMigrationTransfer::updated(function (ServerMigrationTransfer $transfer): void {
        if ($transfer->wasChanged('verified_at')) {
            throw new RuntimeException('The worker was killed.');
        }
    });

    try {
        $this->action->execute($this->server, $this->target, false);
    } catch (RuntimeException) {
    }

    expect(anchorCallSequence())->toContain('destroy-destination')
        ->and(anchorCallSequence())->not->toContain('destroy-source');

    expect($this->server->fresh())
        ->node_id->toBe($this->source->id)
        ->lifecycle->toBe(ServerLifecycle::MIGRATION_FAILED)
        ->flag_reason->toBeNull();
});

it('keeps network changes going for a server flagged only for a copy left behind', function (): void {
    $this->server->raiseFlag(ServerFlagReason::MIGRATION_SOURCE_UNCONFIRMED, [
        'node' => 'pve0', 'node_id' => $this->source->id, 'vmid' => 140,
    ]);

    expect($this->server->fresh()->placementInDoubt())->toBeFalse();

    $this->server->raiseFlag(ServerFlagReason::MISSING_BRIDGE, ['node' => 'pve1', 'bridge' => 'vmbr0']);

    expect($this->server->fresh()->placementInDoubt())->toBeTrue();
});

it('exports again when Anchor restarted and lost the export', function (): void {
    $polls = 0;
    fakeAnchorMigration(['*/api/v1/templates/jobs/*' => function () use (&$polls) {
        return ++$polls === 1
            ? Http::response(['error' => 'no such template job'], 404)
            : Http::response(finishedExport(), 200);
    }]);

    [$step, $transfer] = exportStep($this);
    $job = new ExportGuestJob($step, $transfer->id);

    app()->call([$job, 'handle']);
    expect($step->fresh()->task_upid)->toBeNull();

    app()->call([$job, 'handle']);

    expect($step->fresh()->status)->toBe(DeploymentStatus::COMPLETED)
        ->and($transfer->fresh()->export_attempts)->toBe(2);
});

describe('an export that was cut off', function (): void {
    beforeEach(function (): void {
        $this->guest = (object) [
            'status' => 'running', 'qmpstatus' => 'prelaunch', 'lock' => 'backup',
            // A backup that runs on the node, and guests there that others have locked.
            'isBackingUp' => false, 'others' => [],
        ];
        $guest = $this->guest;

        fakeAnchorMigration([
            '*/pve/*/qemu/150/status/current*' => fn () => Http::response(['data' => array_filter([
                'status' => $guest->status, 'qmpstatus' => $guest->qmpstatus, 'lock' => $guest->lock,
            ]) + ['uptime' => 0, 'cpu' => 0, 'maxmem' => 1024, 'mem' => 0]]),
            // Proxmox lists the killed task until something else starts there.
            '*/pve/*/nodes/pve1/tasks?*' => fn () => Http::response(['data' => [[
                'upid' => 'UPID:vzdump', 'node' => 'pve1', 'pid' => 1, 'pstart' => 1, 'starttime' => 1,
                'type' => 'vzdump', 'id' => '150', 'user' => 'root@pam', 'status' => 'RUNNING',
            ]]]),
            '*/tasks/UPID*vzdump/status' => fn () => Http::response(taskStatusFixture(
                $guest->isBackingUp ? ['status' => 'running', 'exitstatus' => null] : ['exitstatus' => 'unexpected status'],
            )),
            'https://anchor-pve1.example.com/api/v1/pve/*/cluster/resources*' => fn () => Http::response(['data' => array_map(
                fn (int $vmid) => ['id' => "qemu/{$vmid}", 'type' => 'qemu', 'vmid' => $vmid, 'node' => 'pve1', 'status' => 'running', 'lock' => 'backup'],
                [150, ...$guest->others],
            )]),
            '*/nodes/pve1/startall' => function () use ($guest) {
                $guest->lock = null;

                return Http::response(['data' => 'UPID:startall']);
            },
            '*/qemu/150/status/start' => function () use ($guest) {
                [$guest->status, $guest->qmpstatus] = ['running', 'running'];

                return Http::response(['data' => 'UPID:start']);
            },
            '*/qemu/150/status/stop' => function () use ($guest) {
                [$guest->status, $guest->qmpstatus] = ['stopped', 'stopped'];

                return Http::response(['data' => 'UPID:stop']);
            },
        ]);

        [$this->step, $this->transfer] = exportStep($this);
        $this->transfer->forceFill([
            'export_job_id' => 'job-export', 'export_attempts' => 1, 'export_lost_at' => now(),
        ])->save();

        $this->sent = fn () => collect(Http::recorded())
            ->map(fn (array $pair) => $pair[0])
            ->filter(fn (Request $request) => $request->method() !== 'GET')
            ->map(fn (Request $request) => Str::afterLast(parse_url($request->url(), PHP_URL_PATH), '/'))
            ->values()
            ->all();

        $this->export = fn () => app()->call([new ExportGuestJob($this->step, $this->transfer->id), 'handle']);
        $this->putBack = fn () => app()->call([
            new RestartSourceGuestJob($this->transfer->deployment_id, $this->source->id), 'handle',
        ]);
    });

    it('waits for Anchor to clear it before exporting again', function (): void {
        ($this->export)();
        expect(($this->sent)())->toBe([]);

        [$this->guest->status, $this->guest->qmpstatus, $this->guest->lock] = ['stopped', 'stopped', null];
        ($this->export)();

        expect(($this->sent)())->toContain('exports')->not->toContain('startall', 'stop')
            ->and($this->step->fresh()->status)->toBe(DeploymentStatus::COMPLETED);
    });

    it('clears it itself when Anchor does not', function (): void {
        $this->travel(61)->seconds();
        ($this->export)();
        ($this->export)();
        expect(($this->sent)())->toBe(['startall', 'stop']);

        ($this->export)();

        expect(($this->sent)())->toContain('exports')
            ->and($this->step->fresh()->status)->toBe(DeploymentStatus::COMPLETED);
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/startall') && $request['vms'] === '150');
    });

    it('leaves the lock alone while it may be somebody else\'s', function (Closure $use): void {
        $use($this->guest);
        $this->travel(61)->seconds();
        ($this->export)();

        expect(($this->sent)())->toBe([]);

        $this->travel(10)->minutes();
        ($this->export)();
    })->with([
        'a backup runs on the node' => [fn (object $guest) => $guest->isBackingUp = true],
        'another guest has one' => [fn (object $guest) => $guest->others = [151]],
    ])->throws(RuntimeException::class, 'Anchor on pve1 was restarted while it exported the guest.');

    it('starts a server again that somebody else\'s lock keeps it from unlocking, and says what to do', function (): void {
        $this->guest->others = [151];
        $this->step->markFailed(new RuntimeException('Anchor on pve1 was restarted while it exported the guest.'));
        $message = fn () => $this->step->fresh()->error_message;

        ($this->putBack)();
        expect($message())->toBe('Anchor on pve1 was restarted while it exported the guest.');

        $this->travel(61)->seconds();
        ($this->putBack)();
        ($this->putBack)();
        expect($message())->toBe("Anchor on pve1 was restarted while it exported the guest. VM 150 is still locked by the export, so it can't be shut down, backed up or moved. `qm unlock 150` on pve1 removes the lock.")
            ->and(($this->sent)())->toBe(['start']);

        // Its owner shuts it down in the guest, and then the lock goes.
        [$this->guest->status, $this->guest->qmpstatus, $this->guest->lock] = ['stopped', 'stopped', null];
        ($this->putBack)();
        expect($message())->toBe('Anchor on pve1 was restarted while it exported the guest.')
            ->and(($this->sent)())->toBe(['start']);
    });

    it('leaves a server locked that isn\'t its to start', function (Closure $change): void {
        $this->guest->others = [151];
        $change($this);
        $this->travel(61)->seconds();
        ($this->putBack)();

        expect(($this->sent)())->toBe([])
            ->and($this->guest->lock)->toBe('backup');
    })->with([
        'it was off' => [fn (object $test) => $test->transfer->update(['was_running' => false])],
        'it is off, which the lock keeps it' => [fn (object $test) => $test->guest->status = $test->guest->qmpstatus = 'stopped'],
        'it is suspended by now' => [fn (object $test) => $test->server->forceFill(['suspended_at' => now()])->save()],
        'it is being rebuilt by now' => [fn (object $test) => $test->server->deployments()->create([
            'type' => DeploymentType::REINSTALL,
            'status' => DeploymentStatus::RUNNING,
            'should_start_on_completion' => true,
            'requested_at' => now(),
        ])],
    ]);

    it('puts the server back the way it was when the move is undone', function (bool $wasRunning, array $sent): void {
        $this->transfer->forceFill(['was_running' => $wasRunning, 'export_attempts' => 2, 'export_lost_at' => null])->save();
        Queue::fake();
        app(AnchorMigrationRollbackService::class)->rollback($this->transfer);
        Queue::assertPushed(RestartSourceGuestJob::class);

        $before = count(($this->sent)());
        ($this->putBack)();
        $this->travel(61)->seconds();
        ($this->putBack)();
        ($this->putBack)();
        ($this->putBack)();

        expect(array_slice(($this->sent)(), $before))->toBe($sent);
    })->with([
        'it was running' => [true, ['startall', 'stop', 'start']],
        'it was off' => [false, ['startall', 'stop']],
    ]);

    it('clears it for a server that is being rebuilt by now, and nothing else', function (): void {
        $this->server->deployments()->create([
            'type' => DeploymentType::REINSTALL,
            'status' => DeploymentStatus::RUNNING,
            'should_start_on_completion' => true,
            'requested_at' => now(),
        ]);
        $this->travel(61)->seconds();

        ($this->putBack)();
        ($this->putBack)();
        ($this->putBack)();

        expect(($this->sent)())->toBe(['startall', 'stop']);
    });
});

/** @return array{DeploymentStep, ServerMigrationTransfer} an export step that hasn't run yet */
function exportStep(object $test): array
{
    $deployment = $test->server->deployments()->create([
        'type' => DeploymentType::MIGRATE,
        'status' => DeploymentStatus::RUNNING,
        'should_start_on_completion' => false,
        'requested_at' => now(),
    ]);

    $transfer = ServerMigrationTransfer::create([
        'deployment_id' => $deployment->id,
        'server_id' => $test->server->id,
        'source_node_id' => $test->source->id,
        'destination_node_id' => $test->target->id,
        'source_vmid' => 150,
        'destination_vmid' => 900,
        'destination_storage' => 'local-lvm',
        'was_running' => true,
    ]);

    return [$deployment->addSteps([[
        'name' => 'export-guest',
        'status' => DeploymentStatus::PENDING,
        'progress_mode' => ProgressMode::DETERMINATE,
    ]])[0], $transfer];
}

it('says the migration failed when Proxmox could not start the guest on its new node', function (): void {
    fakeAnchorMigration([
        '*/qemu/*/migrate*' => Http::response(migratePreconditions(['running' => true]), 200),
        'https://anchor-pve2.example.com/api/v1/pve/*/tasks/*/status' => Http::response(
            taskStatusFixture(['exitstatus' => 'no physical interface on bridge vmbr0']),
            200,
        ),
    ]);

    try {
        $this->action->execute($this->server, $this->target, false);
    } catch (RuntimeException $exception) {
        expect($exception->getMessage())->toContain('no physical interface on bridge');
    }

    $deployment = $this->server->deployments()->sole();

    expect($deployment->status)->toBe(DeploymentStatus::FAILED)
        ->and($deployment->steps()->where('name', 'start-vm')->sole()->error_message)
        ->toBe('The guest was moved to pve2, but Proxmox could not start it there: no physical interface on bridge vmbr0')
        // It did move, so the record follows it.
        ->and($this->server->fresh())
        ->node_id->toBe($this->target->id)
        ->lifecycle->toBe(ServerLifecycle::MIGRATION_FAILED);
});

it('moves the disk rows to the storage the copy was restored onto', function (): void {
    fakeAnchorMigration(['*/storage' => Http::response(['data' => []], 200)]);

    $second = Storage::factory()->create(['name' => 'nvme', 'cluster_id' => $this->sourceCluster->id]);
    ServerDisk::factory()->create(['server_id' => $this->server->id, 'storage_id' => $this->sourceStorage->id]);
    ServerDisk::factory()->secondary()->create(['server_id' => $this->server->id, 'storage_id' => $second->id]);

    $this->action->execute($this->server, $this->target, false);

    expect($this->server->disks()->pluck('storage_id')->unique()->all())->toBe([$this->destinationStorage->id]);
});

it('refuses a destination whose storage is over its limit for the disks', function (): void {
    fakeAnchorMigration(['*/storage' => Http::response(['data' => []], 200)]);

    ServerDisk::factory()->create(['server_id' => $this->server->id, 'storage_id' => $this->sourceStorage->id, 'size' => 30 * 1024 ** 3]);
    $this->destinationStorage->update(['size' => 25 * 1024 ** 3, 'overallocate' => 0]);

    expect(fn () => $this->action->execute($this->server, $this->target, false))
        ->toThrow(MigrationRefusedException::class, 'has handed out all the disk its overallocation allows');

    Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/templates/exports'));
});

it('undoes the move when an admin cancels it, and leaves nothing marked as failed', function (): void {
    Webhook::create(['url' => 'https://hooks.example.test', 'events' => ['server.move_failed'], 'secret' => Webhook::generateSecret()]);
    fakeAnchorMigration([
        '*/qemu/*/migrate*' => Http::response(migratePreconditions(['running' => true]), 200),
        // Canceled while the export runs.
        '*/api/v1/templates/exports' => function () {
            $this->actingAs(admin())
                ->deleteJson("/api/admin/servers/{$this->server->uuid}/migration")
                ->assertNoContent();

            return Http::response(anchorJob('job-export', 'pending'), 202);
        },
    ]);

    try {
        $this->action->execute($this->server, $this->target, false);
    } catch (MigrationCanceledException) {
        // The sync queue throws what a worker would only record.
    }

    expect(anchorCallSequence())->toContain('start', 'discard')->not->toContain('install', 'destroy-source')
        ->and($this->server->fresh())
        ->lifecycle->toBe(ServerLifecycle::READY)
        ->node_id->toBe($this->source->id)
        ->and($this->server->deployments()->sole()->status)->toBe(DeploymentStatus::FAILED)
        ->and(AuditLog::query()->where('event', AuditEvent::ADMIN_SERVER_MIGRATION_CANCELED)->exists())->toBeTrue()
        ->and(WebhookDelivery::query()->sole()->payload['data'])
        ->deployment->error_code->toBe('canceled')
        ->server->lifecycle->toBe('ready');
});

describe('room for the copy', function (): void {
    beforeEach(function (): void {
        $this->room = function (?int $used, int $sourceFree, int $targetFree): void {
            $space = fn (int $free) => Http::response([
                'exports' => ['path' => '/var/lib/vz/dump/anchor-exports', 'free' => $free * 1024 ** 3, 'total' => 1024 ** 4],
                'downloads' => ['path' => '/var/lib/vz/dump/anchor-downloads', 'free' => $free * 1024 ** 3, 'total' => 1024 ** 4],
            ]);
            fakeAnchorMigration([
                '*/nodes/*/storage' => Http::response(['data' => []]),
                'https://anchor-pve1.example.com/api/v1/templates/space' => $space($sourceFree),
                'https://anchor-pve2.example.com/api/v1/templates/space' => $space($targetFree),
                '*/agent/get-fsinfo' => $used === null
                    ? Http::response(['data' => null, 'message' => "No QEMU guest agent configured\n"], 500)
                    : Http::response(['data' => ['result' => [
                        ['name' => 'sda1', 'mountpoint' => '/', 'type' => 'ext4', 'used-bytes' => $used * 1024 ** 3, 'total-bytes' => 34359738368],
                        // The same one, seen from a container.
                        ['name' => 'sda1', 'mountpoint' => '/var/lib/docker', 'type' => 'ext4', 'used-bytes' => $used * 1024 ** 3, 'total-bytes' => 34359738368],
                    ]]]),
            ]);
        };
        Node::query()->each(fn (Node $node) => $node->forceFill([
            'agent_capabilities' => [...$node->agent_capabilities, AnchorMigrationProtocol::SPACE_CAPABILITY],
        ])->save());
        $this->server->load('node');
        $this->target->refresh();
        ServerDisk::factory()->create(['server_id' => $this->server->id, 'storage_id' => $this->sourceStorage->id, 'size' => 32 * 1024 ** 3]);
    });

    it('refuses before the server is stopped when a system disk is too full', function (int $sourceFree, int $targetFree, string $node): void {
        ($this->room)(20, $sourceFree, $targetFree);

        expect(fn () => $this->action->execute($this->server, $this->target, false))
            ->toThrow(MigrationRefusedException::class, "Moving this server needs up to 20 GiB on {$node}'s system disk, which has 5 GiB free.")
            ->and($this->service->preview($this->server, $this->target)->space->refusal)->not->toBeNull()
            ->and(anchorCallSequence())->not->toContain('shutdown', 'export')
            ->and($this->server->fresh()->lifecycle)->toBe(ServerLifecycle::READY);
    })->with(fn () => [
        'the source' => [5, 100, 'pve1'],
        'the target' => [100, 5, 'pve2'],
    ]);

    it('warns instead when it is unknown how full the disks are', function (int $free, bool $warns): void {
        ($this->room)(null, 100, $free);

        $space = $this->service->preview($this->server, $this->target)->space;

        expect($space->refusal)->toBeNull()
            ->and($space->warning !== null)->toBe($warns);
    })->with(['disks that may not fit' => [10, true], 'disks that fit even when full' => [40, false]]);
});
