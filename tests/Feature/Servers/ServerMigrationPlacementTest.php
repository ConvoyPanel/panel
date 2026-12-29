<?php

use App\Actions\Server\MigrateServerAction;
use App\Enums\Network\AddressState;
use App\Enums\Server\DeploymentStatus;
use App\Enums\Server\MigrationDisposition;
use App\Enums\Server\PowerState;
use App\Exceptions\Service\Server\MigrationRefusedException;
use App\Models\Address;
use App\Models\AddressBlock;
use App\Models\AddressBlockGroup;
use App\Models\Backup;
use App\Models\Cluster;
use App\Models\NetworkInterface;
use App\Models\Node;
use App\Models\Server;
use App\Models\Storage;
use App\Models\User;
use App\Services\Nodes\GuestStateCache;
use App\Services\Servers\ServerMigrationService;
use App\Support\Anchor\AnchorProtocol;
use App\Support\Anchor\AnchorSnippetProtocol;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/*
 * Picking the storage and the network a server goes to, inside a cluster. The
 * Anchor transport's side of it is in ServerMigrationAnchorTest.
 */

beforeEach(function (): void {
    runQueueInline();
    $this->cluster = Cluster::factory()->create();
    [$this->source, $this->target] = collect(['pve1', 'pve2'])->map(fn (string $name) => Node::factory()->create([
        'name' => $name,
        'display_name' => $name,
        'cluster_id' => $this->cluster->id,
        'agent_capabilities' => [AnchorProtocol::PVE_PROXY_CAPABILITY, AnchorSnippetProtocol::CAPABILITY],
    ]))->all();

    $this->storage = fn (string $name, array $attributes = []) => Storage::factory()
        ->create(['name' => $name, 'display_name' => null, 'cluster_id' => $this->cluster->id, ...$attributes]);
    $this->own = ($this->storage)('vmstore');
    $this->other = ($this->storage)('local-lvm');
    $this->source->storages()->attach($this->own);
    $this->target->storages()->attach($this->other);

    $this->pool = AddressBlockGroup::factory()->create(['name' => 'Public']);
    $this->block = AddressBlock::factory()->for($this->pool, 'addressBlockGroup')
        ->create(['base_ip' => '192.0.2.0', 'gateway' => '192.0.2.1', 'prefix_length_from' => 24, 'prefix_length_to' => 32]);
    $this->bridge = function (Node $node, string $name, ?AddressBlockGroup $pool = null, array $attributes = []) {
        $bridge = NetworkInterface::create(['node_id' => $node->id, 'name' => $name, ...$attributes]);
        $pool && $bridge->addressBlockGroups()->attach($pool->id);

        return $bridge;
    };

    $this->server = Server::factory()->create([
        'user_id' => User::factory(),
        'node_id' => $this->source->id,
        'network_interface_id' => ($this->bridge)($this->source, 'vmbr0', $this->pool)->id,
        'storage_id' => $this->own->id,
        'vmid' => 150,
        'smbios_uuid' => FIXTURE_GUEST_UUID,
        'disk' => 40 * 1024 ** 3,
    ]);
    $this->disk = $this->server->disks()->create([
        'interface' => 'scsi0', 'storage_id' => $this->own->id, 'size' => 40 * 1024 ** 3,
    ]);
    $this->held = Address::factory()->for($this->block)->create([
        'ip' => '192.0.2.10', 'server_id' => $this->server->id, 'state' => AddressState::Assigned,
    ]);
    $this->server->forceFill(['primary_ipv4_address_id' => $this->held->id])->save();

    /** Proxmox on both nodes, with the guest's power state kept. */
    $this->answer = function (array $preconditions = []): void {
        $power = ($preconditions['running'] ?? false) ? 'running' : 'stopped';
        $switchTo = function (string $state) use (&$power) {
            $power = $state;

            return Http::response(['data' => 'dummy-upid']);
        };

        fakeProxmox([
            '*/status/shutdown' => fn () => $switchTo('stopped'),
            '*/status/start' => fn () => $switchTo('running'),
            '*/status/current*' => function () use (&$power) {
                return Http::response(['data' => ['status' => $power, 'uptime' => 0, 'cpu' => 0, 'maxmem' => 1024, 'mem' => 0]]);
            },
            '*/qemu/*/migrate*' => fn (Request $request) => $request->method() === 'POST'
                ? null
                : Http::response(migratePreconditions($preconditions)),
            '*/firewall/ipset*' => Http::response(['data' => []]),
        ]);
    };
    $this->migrate = fn (bool $acknowledged = false, ?int $storage = null, ?int $network = null) => app(MigrateServerAction::class)
        ->execute($this->server->fresh(), $this->target->fresh(), $acknowledged, storageId: $storage, interfaceId: $network);
    $this->preview = fn (?int $storage = null, ?int $network = null) => app(ServerMigrationService::class)
        ->preview($this->server->fresh(), $this->target->fresh(), storageId: $storage, interfaceId: $network);
    /** What the panel asked Proxmox for when it moved the guest. */
    $this->sent = fn () => collect(Http::recorded())->map(fn (array $pair) => $pair[0])
        ->first(fn (Request $request) => $request->method() === 'POST' && str_ends_with($request->url(), '/qemu/150/migrate'));
});

it('moves the disks to the one storage the destination has, and records where they are', function (): void {
    ($this->answer)();
    ($this->bridge)($this->target, 'vmbr0', $this->pool);

    ($this->migrate)();

    expect(($this->sent)()['targetstorage'])->toBe('vmstore:local-lvm')
        ->and($this->server->fresh())
        ->node_id->toBe($this->target->id)
        ->storage_id->toBe($this->other->id)
        ->and($this->disk->fresh()->storage_id)->toBe($this->other->id);
});

it('leaves the storages to Proxmox when they keep their name', function (): void {
    ($this->answer)();
    ($this->bridge)($this->target, 'vmbr0', $this->pool);
    $this->target->storages()->attach($this->own);

    ($this->migrate)();

    expect(($this->sent)()->data())->not->toHaveKey('targetstorage')
        ->and($this->server->fresh()->storage_id)->toBe($this->own->id);
});

it('moves a disk of its own only when the destination lacks its storage', function (): void {
    ($this->answer)();
    ($this->bridge)($this->target, 'vmbr0', $this->pool);
    $both = ($this->storage)('bulk');
    $gone = ($this->storage)('scratch');
    $this->source->storages()->attach([$both->id, $gone->id]);
    $this->target->storages()->attach([$both->id, $this->own->id]);
    $stays = $this->server->disks()->create(['interface' => 'scsi1', 'storage_id' => $both->id, 'size' => 1024 ** 3]);
    $moves = $this->server->disks()->create(['interface' => 'scsi2', 'storage_id' => $gone->id, 'size' => 1024 ** 3]);

    ($this->migrate)(storage: $this->other->id);

    expect(explode(',', ($this->sent)()['targetstorage']))->toEqualCanonicalizing(['vmstore:local-lvm', 'scratch:local-lvm'])
        ->and($stays->fresh()->storage_id)->toBe($both->id)
        ->and($moves->fresh()->storage_id)->toBe($this->other->id);
});

it('leaves disks on shared storage where they are', function (): void {
    ($this->answer)();
    ($this->bridge)($this->target, 'vmbr0', $this->pool);
    $this->own->update(['is_pve_shared' => true]);

    $preview = ($this->preview)();

    expect($preview->storages)->toBe([])
        ->and($preview->storageId)->toBeNull()
        ->and($preview->candidate->disposition)->toBe(MigrationDisposition::Preserve);
});

it('takes a node Proxmox only refused for a storage that is replaced', function (): void {
    ($this->bridge)($this->target, 'vmbr0', $this->pool);
    ($this->answer)(['allowed_nodes' => [], 'not_allowed_nodes' => ['pve2' => ['unavailable_storages' => ['vmstore']]]]);

    expect(($this->preview)())
        ->candidate->disposition->toBe(MigrationDisposition::Preserve)
        ->storageId->toBe($this->other->id);
});

it('does not take a storage without room for the disks', function (): void {
    ($this->answer)();
    ($this->bridge)($this->target, 'vmbr0', $this->pool);
    $this->target->storages()->updateExistingPivot($this->other->id, ['discovered_at' => now(), 'discovered_total' => 50 * 1024 ** 3, 'discovered_used' => 20 * 1024 ** 3]);
    $bigger = ($this->storage)('nvme');
    $this->target->storages()->attach($bigger, ['discovered_at' => now(), 'discovered_total' => 100 * 1024 ** 3, 'discovered_used' => 0]);

    $preview = ($this->preview)();

    expect(collect($preview->storages)->firstWhere('id', $this->other->id))
        ->freeBytes->toBe(30 * 1024 ** 3)
        ->refusal->not->toBeNull()
        ->and($preview->storageId)->toBe($bigger->id)
        ->and($preview->candidate->storageFreeBytes)->toBe(100 * 1024 ** 3);

    expect(fn () => ($this->migrate)(storage: $this->other->id))->toThrow(MigrationRefusedException::class, 'local-lvm');
});

it('keeps the addresses on a bridge of another name and connects the server to it', function (): void {
    ($this->answer)(['running' => true]);
    $uplink = ($this->bridge)($this->target, 'vmbr7', $this->pool);

    $preview = ($this->preview)();

    expect($preview)
        ->networkInterfaceId->toBe($uplink->id)
        ->candidate->disposition->toBe(MigrationDisposition::Preserve)
        // Proxmox moves the NIC as it is, and the new node has no bridge of that name.
        ->candidate->canMigrateOnline->toBeFalse()
        ->changes->addresses->toBe([]);

    $deployment = ($this->migrate)();

    expect($deployment->steps()->pluck('name')->all())->toBe(['stop-vm', 'migrate-vm', 'rebind-network', 'start-vm']);

    $writes = collect(Http::recorded())->map(fn (array $pair) => $pair[0])
        ->filter(fn (Request $request) => $request->method() !== 'GET' && str_ends_with($request->url(), '/config'));

    expect($this->server->fresh()->network_interface_id)->toBe($uplink->id)
        ->and($this->held->fresh()->server_id)->toBe($this->server->id)
        ->and($writes->contains(fn (Request $request) => str_contains($request['net0'] ?? '', 'bridge=vmbr7')))->toBeTrue()
        ->and($writes->contains(fn (Request $request) => isset($request['ipconfig0'])))->toBeFalse()
        // Lists show it running at once, not what it was during the move.
        ->and(app(GuestStateCache::class)->stateFor($this->server->fresh()))->toBe(PowerState::RUNNING);
});

it('gives new addresses from the network that was picked, once that is confirmed', function (): void {
    ($this->answer)();
    ($this->bridge)($this->target, 'vmbr0', $this->pool);
    $rack = AddressBlockGroup::factory()->create(['name' => 'Rack B']);
    $block = AddressBlock::factory()->for($rack, 'addressBlockGroup')
        ->create(['base_ip' => '198.51.100.0', 'gateway' => '198.51.100.1', 'prefix_length_from' => 24, 'prefix_length_to' => 32]);
    $free = Address::factory()->for($block)->create(['ip' => '198.51.100.20', 'server_id' => null]);
    $picked = ($this->bridge)($this->target, 'vmbr1', $rack);

    $preview = ($this->preview)(network: $picked->id);

    expect($preview->candidate->disposition)->toBe(MigrationDisposition::Reallocate)
        ->and($preview->changes->addresses[0])->from->toBe('192.0.2.10')->to->toBe('198.51.100.20')
        ->and(collect($preview->networks)->firstWhere('id', $picked->id))
        ->keepsAddresses->toBeFalse()
        ->missingPools->toBe(['Public'])
        ->freeAddresses->toBe(1);

    expect(fn () => ($this->migrate)(network: $picked->id))->toThrow(MigrationRefusedException::class);

    ($this->migrate)(acknowledged: true, network: $picked->id);

    expect($this->server->fresh()->network_interface_id)->toBe($picked->id)
        ->and($free->fresh()->server_id)->toBe($this->server->id)
        ->and($this->held->fresh()->server_id)->toBeNull();
});

it('refuses a storage or network of another node', function (): void {
    ($this->answer)();
    ($this->bridge)($this->target, 'vmbr0', $this->pool);

    expect(fn () => ($this->migrate)(storage: $this->own->id))->toThrow(MigrationRefusedException::class, 'Pick another one.')
        ->and(fn () => ($this->migrate)(network: $this->server->network_interface_id))->toThrow(MigrationRefusedException::class, "That network isn't on pve2.");
});

it('says which port forwards and backups change', function (): void {
    ($this->answer)();
    $nat = ['port_forward_start' => 20000, 'port_forward_end' => 20010];
    $this->server->networkInterface->update([...$nat, 'public_address' => '203.0.113.5']);
    ($this->bridge)($this->target, 'vmbr0', $this->pool, [...$nat, 'public_address' => '203.0.113.5']);
    $neighbor = Server::factory()->create(['node_id' => $this->target->id]);
    $neighbor->portForwards()->create(['protocol' => 'tcp', 'public_port' => 20001, 'private_port' => 22]);
    $this->server->portForwards()->create(['protocol' => 'tcp', 'public_port' => 20001, 'private_port' => 22]);
    $this->server->portForwards()->create(['protocol' => 'tcp', 'public_port' => 20002, 'private_port' => 80]);

    $shared = ($this->storage)('backups', ['is_pve_shared' => true, 'pve_content' => 'backup']);
    $local = ($this->storage)('local', ['is_pve_shared' => false, 'pve_content' => 'backup']);
    $this->source->storages()->attach([$shared->id, $local->id]);
    $this->target->storages()->attach([$shared->id, $local->id]);
    Backup::factory()->for($this->server)->for($shared)->create(['node_id' => $this->source->id]);
    Backup::factory()->for($this->server)->for($local)->count(2)->create(['node_id' => $this->source->id]);
    // It stayed on another node when the server moved before, so this move changes nothing for it.
    Backup::factory()->for($this->server)->for($local)->create(['node_id' => Node::factory()->create()->id]);

    $preview = ($this->preview)();
    $changes = $preview->changes;

    expect($preview->candidate->backupsLeftBehind)->toBe(2)
        ->and($changes)
        ->portForwardCount->toBe(2)
        ->backupCount->toBe(3)
        ->strandedBackupCount->toBe(2)
        ->and($changes->ports)->toHaveCount(1)
        ->and($changes->ports[0])
        ->privatePort->toBe(22)
        ->from->toBe('203.0.113.5:20001')
        ->to->toBe('203.0.113.5:20000')
        ->and($changes->storages[0])->from->toBe('vmstore')->to->toBe('local-lvm');
});

it('takes the picks over the API', function (): void {
    ($this->answer)();
    $uplink = ($this->bridge)($this->target, 'vmbr7', $this->pool);
    $nvme = ($this->storage)('nvme');
    $this->target->storages()->attach($nvme);
    $this->actingAs(User::factory()->create(['is_root_admin' => true]));

    $this->getJson("/api/admin/servers/{$this->server->uuid}/migration/{$this->target->id}?storage_id={$nvme->id}&network_interface_id={$uplink->id}")
        ->assertOk()
        ->assertJsonPath('data.storage_id', $nvme->id)
        ->assertJsonPath('data.network_interface_id', $uplink->id);

    $this->postJson("/api/admin/servers/{$this->server->uuid}/migration", ['node_id' => $this->target->id])
        ->assertConflict()
        ->assertJsonPath('code', 'migration_refused');

    $this->postJson("/api/admin/servers/{$this->server->uuid}/migration", [
        'node_id' => $this->target->id, 'storage_id' => $nvme->id, 'network_interface_id' => $uplink->id,
    ])->assertSuccessful();

    expect($this->server->deployments()->sole()->status)->toBe(DeploymentStatus::COMPLETED);
});
