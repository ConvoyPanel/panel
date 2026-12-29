<?php

use App\Actions\Server\ImportGuestAction;
use App\Enums\Audit\AuditEvent;
use App\Enums\Network\AddressOrigin;
use App\Enums\Network\AddressState;
use App\Enums\Network\AddressStateReason;
use App\Enums\Server\AddressImportVerdict;
use App\Enums\Server\DeploymentStatus;
use App\Enums\Server\DeploymentType;
use App\Enums\Server\ImportBlockReason;
use App\Enums\Server\ServerFlagReason;
use App\Enums\Server\ServerLifecycle;
use App\Exceptions\Service\Server\GuestImportRefusedException;
use App\Exceptions\Service\Server\GuestImportStaleException;
use App\Jobs\Node\ReconcileFirewallPoliciesJob;
use App\Jobs\Node\SyncPortForwardsJob;
use App\Jobs\Server\FinishGuestImportJob;
use App\Jobs\Server\SyncServerProxmoxTagsJob;
use App\Models\Address;
use App\Models\AddressBlock;
use App\Models\AddressBlockGroup;
use App\Models\AuditLog;
use App\Models\Cluster;
use App\Models\NetworkInterface;
use App\Models\Node;
use App\Models\Server;
use App\Models\Storage;
use App\Models\User;
use App\Services\Nodes\NodeChangePause;
use App\Services\Servers\GuestImportService;
use App\Services\Servers\ServerNetworkService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** The fixture config's digest. An import has to send it back. */
const IMPORT_DIGEST = '47fb9b586691ee1d97020370b9e7bfc8382a2db6';

/** One `type=qemu` row as `/cluster/resources` reports it. */
function importGuest(int $vmid, string $node, array $extra = []): array
{
    return array_merge([
        'type' => 'qemu',
        'id' => "qemu/{$vmid}",
        'name' => "vm-{$vmid}",
        'status' => 'running',
        'vmid' => $vmid,
        'node' => $node,
        'maxcpu' => 2,
        'maxmem' => 2147483648,
        'maxdisk' => 10737418240,
        'uptime' => 3600,
    ], $extra);
}

/**
 * Fake both reads import makes: the guest list and one guest's config. The
 * fixture's net0 is on vmbr1, ipconfig0 is 1.1.1.2/24, sata0 is the only disk
 * and ide0 is the cloud-init drive.
 */
function fakeImportReads(array $guests, array $configExtra = []): void
{
    Http::fake([
        '*/cluster/resources' => Http::response(['data' => $guests], 200),
        '*/config' => Http::response(serverConfigFixture($configExtra), 200),
        '*' => Http::response(['data' => 'dummy-upid'], 200),
    ]);
}

beforeEach(function (): void {
    Bus::fake([FinishGuestImportJob::class]);

    $this->cluster = Cluster::factory()->create();
    $this->node = Node::factory()->create(['name' => 'pve1', 'cluster_id' => $this->cluster->id]);

    $this->storage = Storage::factory()->create(['name' => 'local-lvm', 'cluster_id' => $this->cluster->id]);
    $this->node->storages()->attach($this->storage);

    $this->pool = AddressBlockGroup::factory()->create(['name' => 'Public /24']);
    $this->bridge = NetworkInterface::create(['node_id' => $this->node->id, 'name' => 'vmbr1']);
    $this->bridge->addressBlockGroups()->attach($this->pool->id);
    $this->block = AddressBlock::factory()->for($this->pool, 'addressBlockGroup')->create([
        'name' => 'Public',
        'base_ip' => '1.1.1.0',
        'gateway' => '1.1.1.1',
        'prefix_length_from' => 24,
        'prefix_length_to' => 32,
    ]);

    $this->owner = User::factory()->create();
    $this->service = app(GuestImportService::class);
    $this->action = app(ImportGuestAction::class);

    $this->input = fn (array $overrides = []) => array_merge([
        'user_id' => $this->owner->id,
        'name' => 'web-01',
        'hostname' => 'web-01',
        'limits' => ['bandwidth' => -1, 'speed_limit' => null, 'backups' => ['count' => 2, 'size' => 0]],
        'digest' => IMPORT_DIGEST,
        'addresses' => [['ip' => '1.1.1.2', 'decision' => 'claim']],
        'remove_interfaces' => [],
    ], $overrides);
});

it('lists guests Convoy does not own, and not templates', function (): void {
    Server::factory()->create(['node_id' => $this->node->id, 'storage_id' => $this->storage->id, 'vmid' => 102]);
    fakeImportReads([
        importGuest(101, 'pve1'),
        importGuest(102, 'pve1'),
        importGuest(103, 'pve1', ['template' => 1]),
        importGuest(104, 'pve1', ['lock' => 'backup']),
    ]);

    $list = $this->service->importable();

    expect(collect($list->guests)->pluck('vmid')->all())->toBe([101, 104])
        ->and($list->guests[1]->blockReason)->toBe(ImportBlockReason::Locked)
        ->and($list->guests[1]->blockProperties)->toBe(['lock' => 'backup'])
        ->and($list->unreachable)->toBe([]);
});

it('counts the containers it does not list', function (): void {
    fakeImportReads([
        importGuest(101, 'pve1'),
        importGuest(102, 'pve1', ['type' => 'lxc', 'id' => 'lxc/102']),
    ]);

    $list = $this->service->importable();

    expect(collect($list->guests)->pluck('vmid')->all())->toBe([101])
        ->and($list->containerCount)->toBe(1);
});

it('refuses a hostname that is not one', function (): void {
    fakeImportReads([importGuest(101, 'pve1')]);

    $this->actingAs(admin())
        ->postJson("/api/admin/servers/import/guests/{$this->node->id}/101", ($this->input)(['hostname' => 'web 01!']))
        ->assertJsonValidationErrors('hostname');
});

it('says which node it could not ask', function (): void {
    Http::fake(['*/cluster/resources' => Http::response('nope', 500)]);

    $list = $this->service->importable();

    expect($list->guests)->toBe([])
        ->and($list->unreachable[0]->nodeName)->toBe('pve1');
});

it('says in one sentence that a node did not answer', function (Closure $answer, string $reason): void {
    Http::fake(['*/cluster/resources' => $answer]);

    expect($this->service->importable()->unreachable[0]->reason)->toBe($reason);
})->with([
    'no connection' => [
        fn () => fn () => throw new ConnectionException('cURL error 28: Connection timed out after 5001 milliseconds (see https://curl.haxx.se/libcurl/c/libcurl-errors.html) for https://pve1.example.com:2115/api/v1/pve/cluster/resources'),
        "Convoy couldn't reach the node.",
    ],
    'Proxmox does not answer Anchor' => [fn () => Http::response(['error' => 'no route'], 502), "Convoy couldn't reach the node."],
    'Proxmox refuses' => [fn () => Http::response(['message' => "Permission check failed (/, Sys.Audit)\n"], 403), 'Forbidden: Permission check failed (/, Sys.Audit)'],
]);

it('mints an address in a block on the guest\'s bridge, keeping its prefix', function (): void {
    fakeImportReads([importGuest(101, 'pve1')]);

    $preview = $this->service->preview($this->node, 101);
    $address = $preview->addresses[0];

    expect($preview->digest)->toBe(IMPORT_DIGEST)
        ->and($preview->networkInterfaceId)->toBe($this->bridge->id)
        ->and($preview->blockReason)->toBeNull()
        ->and($address->verdict)->toBe(AddressImportVerdict::Mint)
        ->and($address->prefixLength)->toBe(24)
        ->and($address->block->id)->toBe($this->block->id)
        ->and($address->pool->id)->toBe($this->pool->id);
});

it('judges each address against its row', function (array $row, AddressImportVerdict $verdict): void {
    Address::factory()->for($this->block)->create(['ip' => '1.1.1.2', ...$row]);
    fakeImportReads([importGuest(101, 'pve1')]);

    expect($this->service->preview($this->node, 101)->addresses[0]->verdict)->toBe($verdict);
})->with([
    'free' => [['state' => AddressState::Available], AddressImportVerdict::Claim],
    'reserved by an admin' => [['state' => AddressState::Reserved, 'state_reason' => AddressStateReason::Admin], AddressImportVerdict::AdminReserved],
    'structural' => [['state' => AddressState::Reserved, 'state_reason' => AddressStateReason::System], AddressImportVerdict::SystemReserved],
]);

it('names the server already holding the address', function (): void {
    $other = Server::factory()->create(['node_id' => $this->node->id, 'storage_id' => $this->storage->id, 'vmid' => 200, 'name' => 'staging-web']);
    $row = Address::factory()->for($this->block)->create(['ip' => '1.1.1.2', 'server_id' => $other->id, 'state' => AddressState::Assigned]);
    fakeImportReads([importGuest(101, 'pve1')]);

    $address = $this->service->preview($this->node, 101)->addresses[0];

    expect($address->verdict)->toBe(AddressImportVerdict::Conflict)
        ->and($address->addressId)->toBe($row->id)
        ->and($address->holder->name)->toBe('staging-web');
});

it('does not reach a pool attached to another bridge on the same node', function (): void {
    $this->bridge->addressBlockGroups()->detach($this->pool->id);
    NetworkInterface::create(['node_id' => $this->node->id, 'name' => 'vmbr2'])
        ->addressBlockGroups()->attach($this->pool->id);
    fakeImportReads([importGuest(101, 'pve1')]);

    $address = $this->service->preview($this->node, 101)->addresses[0];

    expect($address->verdict)->toBe(AddressImportVerdict::Unreachable)
        ->and($address->pool->id)->toBe($this->pool->id);
});

it('calls an address in no block outside', function (): void {
    fakeImportReads([importGuest(101, 'pve1')], ['ipconfig0' => 'ip=198.51.100.7/24,gw=198.51.100.1']);

    $address = $this->service->preview($this->node, 101)->addresses[0];

    expect($address->verdict)->toBe(AddressImportVerdict::Outside)
        ->and($address->gateway)->toBe('198.51.100.1')
        ->and($address->block)->toBeNull();
});

it('lists every block an ambiguous address falls in', function (): void {
    $wider = AddressBlock::factory()->for($this->pool, 'addressBlockGroup')->create([
        'name' => 'Wider',
        'base_ip' => '1.1.0.0',
        'gateway' => '1.1.0.1',
        'prefix_length_from' => 16,
        'prefix_length_to' => 32,
    ]);
    fakeImportReads([importGuest(101, 'pve1')]);

    $address = $this->service->preview($this->node, 101)->addresses[0];

    expect($address->verdict)->toBe(AddressImportVerdict::Ambiguous)
        ->and(collect($address->candidates)->pluck('id')->sort()->values()->all())
        ->toBe(collect([$this->block->id, $wider->id])->sort()->values()->all());
});

it('calls a block without a name by its network', function (): void {
    $this->block->update(['name' => null]);
    fakeImportReads([importGuest(101, 'pve1')]);
    $preview = fn () => $this->actingAs(admin())
        ->getJson("/api/admin/servers/import/guests/{$this->node->id}/101")
        ->assertOk();

    $preview()->assertJsonPath('data.addresses.0.verdict', 'mint')->assertJsonPath('data.addresses.0.block.name', '1.1.1.0/24');

    $this->bridge->addressBlockGroups()->detach($this->pool->id);
    $preview()->assertJsonPath('data.addresses.0.verdict', 'unreachable')->assertJsonPath('data.addresses.0.block.name', '1.1.1.0/24');

    $this->bridge->addressBlockGroups()->attach($this->pool->id);
    AddressBlock::factory()->for($this->pool, 'addressBlockGroup')->create([
        'name' => null, 'base_ip' => '1.1.0.0', 'gateway' => '1.1.0.1', 'prefix_length_from' => 16, 'prefix_length_to' => 32,
    ]);

    expect($preview()->json('data.addresses.0.candidates.*.name'))->toEqualCanonicalizing(['1.1.1.0/24', '1.1.0.0/16']);
});

it('says which server lost the guest, and imports it', function (): void {
    // The UUID in the fixture's config.
    fakeImportReads([importGuest(101, 'pve1')]);
    $uuid = $this->service->preview($this->node, 101)->smbiosUuid;
    $lost = Server::factory()->create([
        'node_id' => Node::factory()->create()->id, 'storage_id' => $this->storage->id, 'vmid' => 101, 'name' => 'shop', 'smbios_uuid' => $uuid,
    ]);

    // It still has its VM, so this one is a copy.
    expect($this->service->preview($this->node, 101)->previousServer)->toBeNull();

    $lost->raiseFlag(ServerFlagReason::GUEST_MISSING, []);

    expect($this->service->preview($this->node, 101)->previousServer->toArray())->toBe([
        'id' => $lost->id, 'name' => 'shop', 'node_name' => $lost->node->display_name, 'vmid' => 101,
    ]);

    $imported = $this->action->execute($this->node, 101, ($this->input)())['server'];

    expect($imported->vmid)->toBe(101)->and($lost->fresh()->flag_reason)->toBe(ServerFlagReason::GUEST_MISSING);
});

/** A server on another node that lost guest 101, whose UUID is the fixture's. */
function serverThatLostGuest(object $test): Server
{
    $lost = Server::factory()->create([
        'node_id' => Node::factory()->create()->id, 'storage_id' => $test->storage->id, 'vmid' => 160, 'smbios_uuid' => FIXTURE_GUEST_UUID,
    ]);
    $lost->raiseFlag(ServerFlagReason::GUEST_MISSING, []);

    return $lost;
}

it('takes over the addresses of the server that lost the guest, also while changes to nodes are paused', function (): void {
    Bus::fake([FinishGuestImportJob::class, SyncPortForwardsJob::class, ReconcileFirewallPoliciesJob::class]);
    $lost = serverThatLostGuest($this);
    // The wider block has the address too, but that server has it in the other one.
    AddressBlock::factory()->for($this->pool, 'addressBlockGroup')->create([
        'name' => 'Wider', 'base_ip' => '1.1.0.0', 'gateway' => '1.1.0.1', 'prefix_length_from' => 16, 'prefix_length_to' => 32,
    ]);
    [$primary, $second] = collect(['1.1.1.2', '1.1.1.3'])->map(fn (string $ip) => Address::factory()->for($this->block)->create([
        'ip' => $ip, 'prefix_length' => 24, 'server_id' => $lost->id, 'state' => AddressState::Assigned,
    ]))->all();
    $elsewhere = Address::factory()->create(['server_id' => $lost->id, 'state' => AddressState::Assigned]);
    $lost->update(['primary_ipv4_address_id' => $primary->id]);
    fakeImportReads([importGuest(101, 'pve1')]);
    app(NodeChangePause::class)->begin();
    $this->actingAs(admin());
    $path = "/api/admin/servers/import/guests/{$this->node->id}/101";

    $addresses = $this->getJson($path)->assertOk()->json('data.addresses');
    expect(array_column($addresses, 'verdict', 'ip'))->toBe(['1.1.1.2' => 'claim', '1.1.1.3' => 'claim'])
        ->and(array_column($addresses, 'holder')[0]['id'])->toBe($lost->id);

    $this->postJson($path, ($this->input)([
        'addresses' => array_map(fn (array $address) => ['ip' => $address['ip'], 'decision' => 'claim'], $addresses),
    ]))->assertSuccessful();

    $imported = Server::firstWhere('vmid', 101);
    expect($imported->addresses()->orderBy('ip')->pluck('id')->all())->toBe([$primary->id, $second->id])
        ->and($imported->primary_ipv4_address_id)->toBe($primary->id)
        ->and($lost->fresh())->primary_ipv4_address_id->toBe($elsewhere->id)
        ->and($lost->addresses()->sole()->id)->toBe($elsewhere->id);
    Http::assertNotSent(fn ($request) => $request->method() !== 'GET');

    $this->deleteJson("/api/admin/servers/{$lost->uuid}", ['no_purge' => true])->assertNoContent();
    app(NodeChangePause::class)->end();
    Http::swap(new Factory);
    finishImportOf($imported->fresh(), ['enable' => 1], true);

    expect($primary->fresh())->server_id->toBe($imported->id)->state->toBe(AddressState::Assigned)
        ->and($elsewhere->fresh()->state)->toBe(AddressState::Available);
    // Cloud-init keeps the address, and the VM's IP filter lets both through.
    Http::assertSent(fn ($request) => str_starts_with((string) ($request['ipconfig0'] ?? ''), 'ip=1.1.1.2/24'));
    foreach ([$primary, $second] as $address) {
        Http::assertSent(fn ($request) => str_contains($request->url(), '/firewall/ipset/') && str_starts_with((string) ($request['cidr'] ?? ''), $address->ip));
    }
});

it('takes over the address kept for a move that ended after the backup of the panel', function (): void {
    $lost = serverThatLostGuest($this);
    $lost->update(['lifecycle' => ServerLifecycle::MIGRATING]);
    $address = Address::factory()->for($this->block)->create([
        'ip' => '1.1.1.2', 'state' => AddressState::Reserved, 'state_reason' => AddressStateReason::Migration,
        'migration_deployment_id' => $lost->deployments()->create([
            'type' => DeploymentType::MIGRATE, 'status' => DeploymentStatus::RUNNING, 'should_start_on_completion' => true, 'requested_at' => now(),
        ])->id,
    ]);
    fakeImportReads([importGuest(101, 'pve1')]);

    $imported = $this->action->execute($this->node, 101, ($this->input)())['server'];

    expect($address->fresh())->server_id->toBe($imported->id)
        ->state->toBe(AddressState::Assigned)
        ->state_reason->toBeNull()
        ->migration_deployment_id->toBeNull();
});

it('will not import a guest whose addresses Convoy cannot see', function (string $ipconfig): void {
    fakeImportReads([importGuest(101, 'pve1')], ['ipconfig0' => $ipconfig]);

    expect($this->service->preview($this->node, 101)->blockReason)->toBe(ImportBlockReason::NoStaticIp);
})->with([
    'dhcp' => 'ip=dhcp',
    'slaac next to a static v4' => 'ip=1.1.1.2/24,gw=1.1.1.1,ip6=auto',
    'nothing set' => 'gw=1.1.1.1',
]);

it('records every real disk, boot disk first from the boot order', function (): void {
    fakeImportReads([importGuest(101, 'pve1')], [
        'scsi0' => 'local-lvm:vm-101-disk-1,size=40G',
        'ide2' => 'none,media=cdrom',
        'boot' => 'order=scsi0;sata0',
    ]);

    $disks = $this->service->preview($this->node, 101)->disks;

    expect(collect($disks)->pluck('interface')->all())->toBe(['scsi0', 'sata0'])
        ->and($disks[0]->isBoot)->toBeTrue()
        ->and($disks[0]->size)->toBe(40 * 1024 ** 3)
        ->and($disks[1]->isBoot)->toBeFalse();
});

it('will not import a guest with a disk on a storage Convoy has not found', function (): void {
    fakeImportReads([importGuest(101, 'pve1')], ['scsi1' => 'tank:vm-101-disk-2,size=10G']);

    $preview = $this->service->preview($this->node, 101);

    expect($preview->blockReason)->toBe(ImportBlockReason::StorageUnknown)
        ->and($preview->blockProperties)->toBe(['disk' => 'scsi1', 'storage' => 'tank']);
});

it('lists the NICs past net0', function (): void {
    fakeImportReads([importGuest(101, 'pve1')], ['net1' => 'virtio=52:54:00:91:3A:0C,bridge=vmbr2']);

    expect($this->service->preview($this->node, 101)->extraInterfaces)->toBe(['net1']);
});

it('imports the guest as reviewed', function (): void {
    fakeImportReads([importGuest(101, 'pve1')]);

    $server = $this->action->execute($this->node, 101, ($this->input)())['server'];

    expect($server->vmid)->toBe(101)
        ->and($server->name)->toBe('web-01')
        ->and($server->hostname)->toBe('web-01')
        ->and($server->network_interface_id)->toBe($this->bridge->id)
        ->and($server->storage_id)->toBe($this->storage->id)
        ->and($server->lifecycle->value)->toBe('ready')
        ->and($server->bandwidth_limit)->toBe(-1)
        ->and($server->isOverBandwidthQuota())->toBeFalse()
        ->and($server->backup_count_limit)->toBe(2)
        ->and($server->flagged_at)->toBeNull()
        ->and($server->smbios_uuid)->toBe(FIXTURE_GUEST_UUID);

    $disk = $server->disks()->sole();
    expect($disk->interface)->toBe('sata0')
        ->and($disk->is_primary)->toBeTrue();

    $address = $server->addresses()->sole();
    expect($address->ip)->toBe('1.1.1.2')
        ->and((int) $address->prefix_length)->toBe(24)
        ->and($address->state)->toBe(AddressState::Assigned)
        ->and($address->origin)->toBe(AddressOrigin::Imported)
        ->and($server->primary_ipv4_address_id)->toBe($address->id);

    // The rows are all the action writes. The guest is changed by the job.
    Http::assertNotSent(fn ($request) => $request->method() !== 'GET');
});

it('claims an ambiguous address in the block the admin picked', function (): void {
    $wider = AddressBlock::factory()->for($this->pool, 'addressBlockGroup')->create([
        'name' => 'Wider', 'base_ip' => '1.1.0.0', 'gateway' => '1.1.0.1', 'prefix_length_from' => 16, 'prefix_length_to' => 32,
    ]);
    fakeImportReads([importGuest(101, 'pve1')]);

    $server = $this->action->execute($this->node, 101, ($this->input)([
        'addresses' => [['ip' => '1.1.1.2', 'decision' => 'claim', 'address_block_id' => $wider->id]],
    ]))['server'];

    expect($server->addresses()->sole()->address_block_id)->toBe($wider->id);
});

it('imports without an address the admin removed', function (): void {
    fakeImportReads([importGuest(101, 'pve1')]);

    $result = $this->action->execute($this->node, 101, ($this->input)([
        'addresses' => [['ip' => '1.1.1.2', 'decision' => 'remove']],
    ]));

    expect($result['server']->addresses()->count())->toBe(0)
        ->and($result['removedAddresses'])->toBe(['1.1.1.2']);
});

it('refuses a decision that does not fit the address', function (callable $setup, array $addresses): void {
    $setup($this);
    fakeImportReads([importGuest(101, 'pve1')]);

    expect(fn () => $this->action->execute($this->node, 101, ($this->input)(['addresses' => $addresses])))
        ->toThrow(ValidationException::class);

    expect(Server::query()->where('vmid', 101)->exists())->toBeFalse();
})->with([
    'no decision' => [fn () => null, []],
    'an address the guest does not use' => [fn () => null, [['ip' => '1.1.1.2', 'decision' => 'claim'], ['ip' => '1.1.1.3', 'decision' => 'claim']]],
    'claiming an address another server holds' => [function ($test): void {
        $other = Server::factory()->create(['node_id' => $test->node->id, 'storage_id' => $test->storage->id, 'vmid' => 200]);
        Address::factory()->for($test->block)->create(['ip' => '1.1.1.2', 'server_id' => $other->id, 'state' => AddressState::Assigned]);
    }, [['ip' => '1.1.1.2', 'decision' => 'claim']]],
    'an address that another server holds in the block picked for it' => [function ($test): void {
        $wider = AddressBlock::factory()->for($test->pool, 'addressBlockGroup')->create([
            'id' => 9001, 'name' => 'Wider', 'base_ip' => '1.1.0.0', 'gateway' => '1.1.0.1', 'prefix_length_from' => 16, 'prefix_length_to' => 32,
        ]);
        Address::factory()->for($wider)->create(['ip' => '1.1.1.2', 'server_id' => Server::factory()->create()->id, 'state' => AddressState::Assigned]);
    }, [['ip' => '1.1.1.2', 'decision' => 'claim', 'address_block_id' => 9001]]],
    'an ambiguous claim naming a block that is not a candidate' => [function ($test): void {
        AddressBlock::factory()->for($test->pool, 'addressBlockGroup')->create([
            'name' => 'Wider', 'base_ip' => '1.1.0.0', 'gateway' => '1.1.0.1', 'prefix_length_from' => 16, 'prefix_length_to' => 32,
        ]);
    }, [['ip' => '1.1.1.2', 'decision' => 'claim', 'address_block_id' => 999999]]],
]);

it('wants every NIC past net0 confirmed for removal', function (): void {
    fakeImportReads([importGuest(101, 'pve1')], ['net1' => 'virtio=52:54:00:91:3A:0C,bridge=vmbr2']);

    expect(fn () => $this->action->execute($this->node, 101, ($this->input)()))
        ->toThrow(ValidationException::class);

    $result = $this->action->execute($this->node, 101, ($this->input)(['remove_interfaces' => ['net1']]));

    expect($result['removedInterfaces'])->toBe(['net1']);
});

it('imports a guest without a network card, without its address', function (): void {
    $config = serverConfigFixture();
    unset($config['data']['net0']);
    Http::fake([
        '*/cluster/resources' => Http::response(['data' => [importGuest(101, 'pve1')]]),
        '*/config' => Http::response($config),
        '*' => Http::response(['data' => []]),
    ]);

    expect($this->service->preview($this->node, 101)->bridge)->toBeNull()
        // There is no bridge that would lead to it.
        ->and(fn () => $this->action->execute($this->node, 101, ($this->input)()))->toThrow(ValidationException::class);

    $server = $this->action->execute($this->node, 101, ($this->input)([
        'addresses' => [['ip' => '1.1.1.2', 'decision' => 'remove']],
    ]))['server'];

    expect($server->network_interface_id)->toBeNull()
        ->and($server->addresses()->count())->toBe(0);
});

it('wants the bridge in Convoy before it imports', function (): void {
    fakeImportReads([importGuest(101, 'pve1')], ['net0' => 'virtio=66:87:C3:0D:86:13,bridge=vmbr9']);

    expect(fn () => $this->action->execute($this->node, 101, ($this->input)(['addresses' => [['ip' => '1.1.1.2', 'decision' => 'remove']]])))
        ->toThrow(ValidationException::class);
});

it('will not strip a VLAN tag', function (): void {
    fakeImportReads([importGuest(101, 'pve1')], ['net0' => 'virtio=66:87:C3:0D:86:13,bridge=vmbr1,tag=40']);

    expect(fn () => $this->action->execute($this->node, 101, ($this->input)()))
        ->toThrow(ValidationException::class);

    $this->bridge->forceFill(['is_vlan_aware' => true])->save();

    expect($this->action->execute($this->node, 101, ($this->input)())['server']->vlan_tag)->toBe(40);
});

it('refuses when the guest changed since the preview', function (): void {
    fakeImportReads([importGuest(101, 'pve1')]);

    expect(fn () => $this->action->execute($this->node, 101, ($this->input)(['digest' => 'stale'])))
        ->toThrow(GuestImportStaleException::class);
});

it('refuses a guest that cannot be imported', function (): void {
    fakeImportReads([importGuest(101, 'pve1')], ['ipconfig0' => 'ip=dhcp']);

    expect(fn () => $this->action->execute($this->node, 101, ($this->input)(['addresses' => []])))
        ->toThrow(GuestImportRefusedException::class);
});

it('lists, previews and imports over the admin API', function (): void {
    fakeImportReads([importGuest(101, 'pve1')], ['net1' => 'virtio=52:54:00:91:3A:0C,bridge=vmbr2']);
    $admin = User::factory()->create(['is_root_admin' => true]);

    $this->actingAs($admin)
        ->getJson('/api/admin/servers/import/guests')
        ->assertOk()
        ->assertJsonPath('data.guests.0.vmid', 101);

    $this->actingAs($admin)
        ->getJson("/api/admin/servers/import/guests/{$this->node->id}/101")
        ->assertOk()
        ->assertJsonPath('data.addresses.0.verdict', 'mint')
        ->assertJsonPath('data.extra_interfaces.0', 'net1');

    $this->actingAs($admin)
        ->postJson("/api/admin/servers/import/guests/{$this->node->id}/101", ($this->input)(['remove_interfaces' => ['net1']]))
        ->assertCreated()
        ->assertJsonPath('data.name', 'web-01');

    $server = Server::query()->where('vmid', 101)->sole();

    Bus::assertDispatched(FinishGuestImportJob::class, fn ($job) => $job->server->is($server) && $job->removeInterfaces === ['net1']);

    expect(AuditLog::query()->where('event', AuditEvent::ADMIN_SERVER_IMPORTED)->sole()->properties)
        ->toMatchArray(['node' => 'pve1', 'vmid' => 101, 'addresses_claimed' => 1, 'addresses_removed' => [], 'interfaces_removed' => ['net1']]);
});

it('answers a stale import with its own code', function (): void {
    fakeImportReads([importGuest(101, 'pve1')]);
    $admin = User::factory()->create(['is_root_admin' => true]);

    $this->actingAs($admin)
        ->postJson("/api/admin/servers/import/guests/{$this->node->id}/101", ($this->input)(['digest' => 'stale']))
        ->assertConflict()
        ->assertJsonPath('code', 'import_stale');
});

it('removes the extra NICs on the guest, then syncs its network', function (): void {
    $server = Server::factory()->create(['node_id' => $this->node->id, 'storage_id' => $this->storage->id, 'vmid' => 101, 'smbios_uuid' => FIXTURE_GUEST_UUID]);
    fakeImportReads([], ['net1' => 'virtio=52:54:00:91:3A:0C,bridge=vmbr2', 'ipconfig1' => 'ip=10.0.0.2/24']);

    $network = Mockery::mock(ServerNetworkService::class);
    $network->shouldReceive('syncSettings')->once()->with(Mockery::on(fn ($synced) => $synced->is($server)));
    app()->instance(ServerNetworkService::class, $network);

    app()->call([new FinishGuestImportJob($server, ['net1']), 'handle']);

    Http::assertSent(fn ($request) => $request->method() === 'PUT'
        && str_ends_with($request->url(), '/config')
        && $request['delete'] === 'net1,ipconfig1');
});

it("gives a copy of another server's VM a UUID of its own, and leaves every other one's alone", function (bool $isCopy): void {
    $smbios = $original = 'base64=1,uuid='.FIXTURE_GUEST_UUID.',serial=YWJj';
    Http::fake([
        '*/config' => function ($request) use (&$smbios) {
            $smbios = $request['smbios1'] ?? $smbios;

            return Http::response(serverConfigFixture(['smbios1' => $smbios]));
        },
        '*' => Http::response(['data' => []]),
    ]);
    $this->mock(ServerNetworkService::class)->shouldReceive('syncSettings')->once();
    Server::factory()->create(['smbios_uuid' => $isCopy ? FIXTURE_GUEST_UUID : (string) Str::uuid()]);
    $server = Server::factory()->create([
        'node_id' => $this->node->id, 'storage_id' => $this->storage->id, 'vmid' => 101,
        'smbios_uuid' => $isCopy ? null : FIXTURE_GUEST_UUID,
    ]);
    // A poll can look at the VM before the job does.
    $server->raiseFlag(ServerFlagReason::IDENTITY_MISMATCH, ['vmid' => 101, 'node' => 'pve1']);

    app()->call([new FinishGuestImportJob($server), 'handle']);

    $uuid = $server->fresh()->smbios_uuid;
    expect($uuid === FIXTURE_GUEST_UUID)->toBe(! $isCopy)
        ->and($smbios)->toBe(str_replace(FIXTURE_GUEST_UUID, $uuid, $original))
        ->and($server->fresh()->flag_reason)->toBeNull();
})->with(['a copy' => true, 'any other VM' => false]);

/** The finish job against a guest whose firewall has these options and whose net0 has or lacks `firewall=1`. */
function finishImportOf(Server $server, array $options, bool $isNicFiltered): void
{
    Http::fake([
        '*/config' => Http::response(serverConfigFixture([
            'net0' => 'virtio=52:54:00:91:3A:0B,bridge=vmbr1'.($isNicFiltered ? ',firewall=1' : ''),
        ])),
        '*/firewall/options' => fn ($request) => $request->method() === 'GET'
            ? Http::response(['data' => ['digest' => 'abc', ...$options]])
            : Http::response(['data' => null]),
        '*/status/current' => Http::response(['data' => serverStateFixture()]),
        '*' => Http::response(['data' => []]),
    ]);

    app()->call([new FinishGuestImportJob($server), 'handle']);
}

it('keeps traffic flowing to a guest whose firewall the import turns on', function (array $options, bool $isNicFiltered, array $policies): void {
    $server = Server::factory()->create(['node_id' => $this->node->id, 'storage_id' => $this->storage->id, 'vmid' => 101, 'smbios_uuid' => FIXTURE_GUEST_UUID]);

    finishImportOf($server, $options, $isNicFiltered);

    $writes = Http::recorded(fn ($request) => $request->method() === 'PUT' && str_ends_with($request->url(), '/firewall/options'))
        ->map(fn (array $pair) => $pair[0]->data())
        ->values();

    $on = ['enable' => true, 'ipfilter' => true];

    // The policies go first: between the two writes the guest would be cut off.
    expect($writes->all())->toEqual($policies === [] ? [$on] : [$policies, $on]);
})->with([
    'firewall off' => [[], false, ['policy_in' => 'ACCEPT', 'policy_out' => 'ACCEPT']],
    'firewall on, but not on its NIC' => [['enable' => 1], false, ['policy_in' => 'ACCEPT', 'policy_out' => 'ACCEPT']],
    'firewall off, with a policy chosen' => [['enable' => 0, 'policy_in' => 'DROP'], true, ['policy_out' => 'ACCEPT']],
    'firewall on, without a policy' => [['enable' => 1], true, []],
    'firewall on, dropping' => [['enable' => 1, 'policy_in' => 'DROP'], true, []],
]);

it('says when the import puts old firewall rules into effect', function (array $options, array $rules, bool $isNicFiltered, bool $hasDormant): void {
    Http::fake([
        '*/config' => Http::response(serverConfigFixture([
            'net0' => 'virtio=52:54:00:91:3A:0B,bridge=vmbr1'.($isNicFiltered ? ',firewall=1' : ''),
        ])),
        '*/firewall/options' => Http::response(['data' => $options]),
        '*/firewall/rules' => Http::response(['data' => $rules]),
        '*' => Http::response(['data' => []]),
    ]);

    expect($this->service->preview($this->node, 101)->hasDormantFirewallRules)->toBe($hasDormant);
})->with([
    'nothing set' => [[], [], false, false],
    'a rule, firewall off' => [[], [['pos' => 0, 'type' => 'in', 'action' => 'DROP', 'enable' => 1]], true, true],
    'a rule, no firewall on the NIC' => [['enable' => 1], [['pos' => 0, 'type' => 'in', 'action' => 'DROP', 'enable' => 1]], false, true],
    'a rule that is off' => [[], [['pos' => 0, 'type' => 'in', 'action' => 'DROP', 'enable' => 0]], true, false],
    'a dropping policy, firewall off' => [['policy_in' => 'DROP'], [], true, true],
    'rules that are in effect' => [['enable' => 1, 'policy_in' => 'DROP'], [['pos' => 0, 'type' => 'in', 'action' => 'ACCEPT', 'enable' => 1]], true, false],
]);

it('renames the adopted audit event, in the log and in webhook subscriptions', function (): void {
    $log = AuditLog::query()->forceCreate([
        'event' => 'admin.server.created',
        'properties' => [],
    ]);
    DB::table('audit_logs')->where('id', $log->id)->update(['event' => 'admin.server.adopted']);
    $webhook = DB::table('webhooks')->insertGetId([
        'uuid' => (string) Str::uuid(),
        'url' => 'https://example.com/hook',
        'secret' => 'x',
        'events' => json_encode(['admin.server.adopted', 'admin.server.created']),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    (require database_path('migrations/2026_12_08_000005_rename_the_adopted_audit_event.php'))->up();

    expect(DB::table('audit_logs')->where('id', $log->id)->value('event'))->toBe('admin.server.imported')
        ->and(json_decode(DB::table('webhooks')->where('id', $webhook)->value('events'), true))
        ->toBe(['admin.server.imported', 'admin.server.created']);
});

it('offers the tags the guest has in Proxmox, and imports with the ones chosen', function (): void {
    Bus::fake([FinishGuestImportJob::class, SyncServerProxmoxTagsJob::class]);
    fakeImportReads([importGuest(101, 'pve1')], ['tags' => 'NoMail;db_2;web']);
    $admin = User::factory()->create(['is_root_admin' => true]);
    $url = "/api/admin/servers/import/guests/{$this->node->id}/101";

    // db_2 has a character that Convoy's tags don't.
    $this->actingAs($admin)->getJson($url)->assertOk()->assertJsonPath('data.tags', ['nomail', 'web']);
    $this->actingAs($admin)->postJson($url, ($this->input)(['tags' => ['db_2']]))->assertJsonValidationErrorFor('tags.0');
    $this->actingAs($admin)->postJson($url, ($this->input)(['tags' => ['Web ', 'managed']]))->assertCreated();

    $server = Server::query()->where('vmid', 101)->sole();

    expect($server->tags)->toBe(['managed', 'web'])
        ->and($server->proxmox_tags_pending)->toBeTrue();
    Bus::assertDispatched(SyncServerProxmoxTagsJob::class);
});

it('leaves the VM alone while changes to nodes are paused, and finishes after', function (): void {
    Bus::fake([FinishGuestImportJob::class, SyncServerProxmoxTagsJob::class, SyncPortForwardsJob::class, ReconcileFirewallPoliciesJob::class]);
    fakeImportReads([importGuest(101, 'pve1')]);
    app(NodeChangePause::class)->begin();

    $this->actingAs(admin())
        ->postJson("/api/admin/servers/import/guests/{$this->node->id}/101", ($this->input)(['tags' => ['web']]))
        ->assertSuccessful();

    Bus::assertNotDispatched(FinishGuestImportJob::class);
    Bus::assertNotDispatched(SyncServerProxmoxTagsJob::class);

    app(NodeChangePause::class)->end();

    Bus::assertDispatchedTimes(FinishGuestImportJob::class, 1);
    Bus::assertDispatchedTimes(SyncServerProxmoxTagsJob::class, 1);
});
