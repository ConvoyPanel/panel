<?php

use App\Enums\Cluster\ClusterFlagReason;
use App\Enums\Network\AddressState;
use App\Enums\Server\MigrationDisposition;
use App\Enums\Server\MigrationTransport;
use App\Models\Address;
use App\Models\AddressBlock;
use App\Models\AddressBlockGroup;
use App\Models\Cluster;
use App\Models\NetworkInterface;
use App\Models\Node;
use App\Models\Server;
use App\Models\Storage;
use App\Models\User;
use App\Services\Servers\MigrationNetworkService;
use App\Services\Servers\ServerMigrationService;
use App\Support\Anchor\AnchorSnippetProtocol;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    $this->cluster = Cluster::factory()->create();
    $this->source = Node::factory()
        ->create(['name' => 'pve1', 'display_name' => 'pve1', 'cluster_id' => $this->cluster->id]);
    $this->target = Node::factory()
        ->create([
            'name' => 'pve2', 'display_name' => 'pve2',
            'cluster_id' => $this->cluster->id,
            'agent_capabilities' => [AnchorSnippetProtocol::CAPABILITY],
        ]);

    $this->pool = AddressBlockGroup::factory()->create(['name' => 'Public /24']);
    $this->block = AddressBlock::factory()->for($this->pool, 'addressBlockGroup')
        ->create(['base_ip' => '192.0.2.0', 'gateway' => '192.0.2.1', 'prefix_length_from' => 24, 'prefix_length_to' => 32]);

    $this->sourceBridge = NetworkInterface::create(['node_id' => $this->source->id, 'name' => 'vmbr0']);
    $this->sourceBridge->addressBlockGroups()->attach($this->pool->id);

    $storage = Storage::factory()->create();
    $this->source->storages()->attach($storage);
    $this->target->storages()->attach($storage);

    $this->server = Server::factory()->create([
        'user_id' => User::factory(),
        'node_id' => $this->source->id,
        'network_interface_id' => $this->sourceBridge->id,
        'storage_id' => $storage->id,
        'vmid' => 150,
    ]);

    Address::factory()->for($this->block)->create([
        'ip' => '192.0.2.10',
        'server_id' => $this->server->id,
        'state' => AddressState::Assigned,
    ]);

    $this->service = app(ServerMigrationService::class);
});

it('preserves the addresses when the destination bridge carries the same pool', function (): void {
    fakeMigrationPreflight();

    $bridge = NetworkInterface::create(['node_id' => $this->target->id, 'name' => 'vmbr0']);
    $bridge->addressBlockGroups()->attach($this->pool->id);

    $plan = $this->service->plan($this->server);

    expect($plan->candidates)->toHaveCount(1)
        ->and($plan->candidates[0]->nodeName)->toBe('pve2')
        ->and($plan->candidates[0]->disposition)->toBe(MigrationDisposition::Preserve)
        ->and($plan->candidates[0]->bridgeName)->toBe('vmbr0');
});

it('blocks a destination that is not taking new servers', function (): void {
    fakeMigrationPreflight();

    $bridge = NetworkInterface::create(['node_id' => $this->target->id, 'name' => 'vmbr0']);
    $bridge->addressBlockGroups()->attach($this->pool->id);
    $this->target->update(['is_accepting_servers' => false]);

    $plan = $this->service->plan($this->server);

    expect($plan->candidates[0]->disposition)->toBe(MigrationDisposition::Blocked)
        ->and($plan->candidates[0]->blockedReason)->toBe("This node isn't taking new servers.");
});

it('blocks when the destination has a same-named bridge that is not attached to the pool', function (): void {
    // The topology model is incomplete rather than genuinely different, and PVE
    // treats the two vmbr0s as one network. Guessing between those is the
    // failure mode the whole design exists to avoid.
    fakeMigrationPreflight();

    NetworkInterface::create(['node_id' => $this->target->id, 'name' => 'vmbr0']);

    $plan = $this->service->plan($this->server);

    expect($plan->candidates[0]->disposition)->toBe(MigrationDisposition::Blocked)
        ->and($plan->candidates[0]->blockedReason)
        ->toContain('Public /24')
        ->toContain('vmbr0');
});

it('reallocates when the destination fronts genuinely different networks', function (): void {
    fakeMigrationPreflight();

    $otherPool = AddressBlockGroup::factory()->create(['name' => 'Rack B /24']);
    $otherBlock = AddressBlock::factory()->for($otherPool, 'addressBlockGroup')
        ->create(['base_ip' => '198.51.100.0', 'gateway' => '198.51.100.1', 'prefix_length_from' => 24, 'prefix_length_to' => 32]);
    Address::factory()->for($otherBlock)->create(['ip' => '198.51.100.20', 'server_id' => null]);

    // No vmbr0 on pve2 at all: the networks really are different.
    $bridge = NetworkInterface::create(['node_id' => $this->target->id, 'name' => 'vmbr1']);
    $bridge->addressBlockGroups()->attach($otherPool->id);

    $plan = $this->service->plan($this->server);

    expect($plan->candidates[0]->disposition)->toBe(MigrationDisposition::Reallocate)
        ->and($plan->candidates[0]->bridgeName)->toBe('vmbr1')
        // A new address only reaches the guest through a reboot, so an online
        // migration is never on offer here.
        ->and($plan->candidates[0]->canMigrateOnline)->toBeFalse();
});

it('shows the addresses the server would lose and gain before anything is committed', function (): void {
    fakeMigrationPreflight();

    $otherPool = AddressBlockGroup::factory()->create(['name' => 'Rack B /24']);
    $otherBlock = AddressBlock::factory()->for($otherPool, 'addressBlockGroup')
        ->create(['base_ip' => '198.51.100.0', 'gateway' => '198.51.100.1', 'prefix_length_from' => 24, 'prefix_length_to' => 32]);
    Address::factory()->for($otherBlock)->create(['ip' => '198.51.100.20', 'server_id' => null]);

    $bridge = NetworkInterface::create(['node_id' => $this->target->id, 'name' => 'vmbr1']);
    $bridge->addressBlockGroups()->attach($otherPool->id);

    $preview = $this->service->preview($this->server, $this->target);

    expect($preview->released)->toHaveCount(1)
        ->and($preview->released[0]->ip)->toBe('192.0.2.10')
        ->and($preview->allocated)->toHaveCount(1)
        ->and($preview->allocated[0]->ip)->toBe('198.51.100.20')
        ->and($preview->isShortOnAddresses)->toBeFalse();
});

it('leaves the previewed address free, having only looked at it', function (): void {
    // The preview runs the real allocator and rolls it back, so what it shows is
    // what a commit would hand out. It must not be a reservation.
    fakeMigrationPreflight();

    $otherPool = AddressBlockGroup::factory()->create(['name' => 'Rack B /24']);
    $otherBlock = AddressBlock::factory()->for($otherPool, 'addressBlockGroup')
        ->create(['base_ip' => '198.51.100.0', 'gateway' => '198.51.100.1', 'prefix_length_from' => 24, 'prefix_length_to' => 32]);
    $free = Address::factory()->for($otherBlock)->create(['ip' => '198.51.100.20', 'server_id' => null]);

    $bridge = NetworkInterface::create(['node_id' => $this->target->id, 'name' => 'vmbr1']);
    $bridge->addressBlockGroups()->attach($otherPool->id);

    $this->service->preview($this->server, $this->target);

    expect($free->fresh())->state->toBe(AddressState::Available)->server_id->toBeNull();
});

it('blocks a destination that has no bridge with free addresses', function (): void {
    fakeMigrationPreflight();

    // A bridge with no pool on it can carry nothing.
    NetworkInterface::create(['node_id' => $this->target->id, 'name' => 'vmbr1']);

    $plan = $this->service->plan($this->server);

    expect($plan->candidates[0]->disposition)->toBe(MigrationDisposition::Blocked)
        ->and($plan->candidates[0]->blockedReason)->toBe('No bridge on pve2 has an address pool for this server. Attach one in IPAM.');
});

it('passes on what Proxmox itself refuses rather than re-deriving it', function (): void {
    fakeMigrationPreflight([
        'allowed_nodes' => ['pve1'],
        'not_allowed_nodes' => ['pve2' => ['unavailable_storages' => ['local-lvm']]],
    ]);

    $bridge = NetworkInterface::create(['node_id' => $this->target->id, 'name' => 'vmbr0']);
    $bridge->addressBlockGroups()->attach($this->pool->id);

    $plan = $this->service->plan($this->server);

    expect($plan->candidates[0]->disposition)->toBe(MigrationDisposition::Blocked)
        ->and($plan->candidates[0]->blockedReason)->toContain('local-lvm');
});

it('offers a member that Proxmox 9.3 accepts, although it also lists it under not_allowed_nodes', function (): void {
    // PVE 9.3 adds an empty entry for every member it checks. An empty one
    // means nothing is in the way.
    fakeMigrationPreflight([
        'allowed_nodes' => ['pve2'],
        'not_allowed_nodes' => json_decode('{"pve2": {}}', true),
    ]);

    $bridge = NetworkInterface::create(['node_id' => $this->target->id, 'name' => 'vmbr0']);
    $bridge->addressBlockGroups()->attach($this->pool->id);

    $candidate = $this->service->plan($this->server)->candidates[0];

    expect($candidate->transport)->toBe(MigrationTransport::Cluster)
        ->and($candidate->disposition)->toBe(MigrationDisposition::Preserve)
        ->and($candidate->blockedReason)->toBeNull();
});

it('offers a member of a cluster whose preflight sends no allowed_nodes', function (): void {
    fakeMigrationPreflight(['allowed_nodes' => null, 'not_allowed_nodes' => null]);

    $bridge = NetworkInterface::create(['node_id' => $this->target->id, 'name' => 'vmbr0']);
    $bridge->addressBlockGroups()->attach($this->pool->id);

    expect($this->service->plan($this->server)->candidates[0]->disposition)->toBe(MigrationDisposition::Preserve);
});

it('blocks every destination while a device is passed through to the guest', function (): void {
    fakeMigrationPreflight(['local_resources' => ['hostpci0']]);

    $bridge = NetworkInterface::create(['node_id' => $this->target->id, 'name' => 'vmbr0']);
    $bridge->addressBlockGroups()->attach($this->pool->id);

    $plan = $this->service->plan($this->server);

    expect($plan->localResources)->toBe(['hostpci0'])
        ->and($plan->candidates[0]->disposition)->toBe(MigrationDisposition::Blocked)
        ->and($plan->candidates[0]->blockedReason)->toContain('hostpci0');
});

it('offers a standalone node the Anchor transport rather than nothing', function (): void {
    fakeMigrationPreflight();
    $standalone = Cluster::factory()->standalone()->create();
    $this->source->forceFill(['cluster_id' => $standalone->id])->save();

    $plan = $this->service->plan($this->server->fresh());

    // A node with no cluster used to have nowhere to go at all. It still has
    // no `qm migrate` destination, which is why the one candidate here is the
    // other transport rather than the same one relabeled.
    expect($plan->candidates)->toHaveCount(1)
        ->and($plan->candidates[0]->transport)->toBe(MigrationTransport::Anchor)
        ->and($plan->emptyReason)->toBeNull();
});

it('says so plainly when no other node is registered at all', function (): void {
    $this->target->delete();

    $plan = $this->service->plan($this->server->fresh());

    expect($plan->candidates)->toBeEmpty()
        ->and($plan->emptyReason)->toContain('No other node');

    // Nothing was asked of PVE: there was no question to ask.
    Http::assertNothingSent();
});

it('blocks a server on a VLAN when the bridge there does not carry it', function (): void {
    fakeMigrationPreflight();
    $this->sourceBridge->forceFill(['is_vlan_aware' => true])->save();
    $this->server->update(['vlan_tag' => 100]);

    $bridge = NetworkInterface::create(['node_id' => $this->target->id, 'name' => 'vmbr0']);
    $bridge->addressBlockGroups()->attach($this->pool->id);

    $candidate = fn () => $this->service->plan($this->server->fresh())->candidates[0];

    expect($candidate())
        ->disposition->toBe(MigrationDisposition::Blocked)
        ->blockedReason->toBe('"vmbr0" on pve2 doesn\'t carry VLAN 100, which this server uses. Make the bridge VLAN-aware in Proxmox and allow that tag.');

    $bridge->forceFill(['is_vlan_aware' => true])->save();

    expect($candidate()->disposition)->toBe(MigrationDisposition::Preserve);
});

it('only moves a server on a VLAN onto another bridge that carries it', function (): void {
    fakeMigrationPreflight();
    $this->sourceBridge->forceFill(['is_vlan_aware' => true])->save();
    $this->server->update(['vlan_tag' => 100]);

    $pool = AddressBlockGroup::factory()->create(['name' => 'Rack B']);
    $block = AddressBlock::factory()->for($pool, 'addressBlockGroup')
        ->create(['base_ip' => '198.51.100.0', 'gateway' => '198.51.100.1', 'prefix_length_from' => 24, 'prefix_length_to' => 32]);
    Address::factory()->for($block)->create(['ip' => '198.51.100.20', 'server_id' => null]);
    $bridge = NetworkInterface::create(['node_id' => $this->target->id, 'name' => 'vmbr1']);
    $bridge->addressBlockGroups()->attach($pool->id);

    $candidate = fn () => $this->service->plan($this->server->fresh())->candidates[0];

    expect($candidate())
        ->disposition->toBe(MigrationDisposition::Blocked)
        ->blockedReason->toBe('pve2 has no bridge that carries VLAN 100, which this server uses. Make one VLAN-aware in Proxmox and allow that tag.');

    $bridge->forceFill(['is_vlan_aware' => true])->save();

    expect($candidate())
        ->disposition->toBe(MigrationDisposition::Reallocate)
        ->bridgeName->toBe('vmbr1');
});

it('says when the destination has no pool for the server, rather than too few addresses', function (?int $serverTag, ?int $poolTag, string $reason, string $networkReason): void {
    fakeMigrationPreflight();
    $this->sourceBridge->forceFill(['is_vlan_aware' => true])->save();
    $this->server->update(['vlan_tag' => $serverTag]);

    $bridge = NetworkInterface::create(['node_id' => $this->target->id, 'name' => 'vmbr1', 'is_vlan_aware' => true]);
    if ($poolTag !== null) {
        $pool = AddressBlockGroup::factory()->create();
        Address::factory()->for(AddressBlock::factory()->for($pool, 'addressBlockGroup')
            ->create(['base_ip' => '198.51.100.0', 'gateway' => '198.51.100.1', 'prefix_length_from' => 24, 'prefix_length_to' => 32]))
            ->create(['ip' => '198.51.100.20', 'server_id' => null]);
        $bridge->addressBlockGroups()->attach($pool->id, ['vlan_tag' => $poolTag]);
    }

    expect($this->service->plan($this->server->fresh())->candidates[0]->blockedReason)->toBe($reason)
        ->and(app(MigrationNetworkService::class)->options($this->server->fresh(), $this->target)[0]->refusal)->toBe($networkReason);
})->with([
    'another VLAN' => [100, 200, 'No bridge on pve2 has an address pool for VLAN 100, which this server uses. Attach one in IPAM.', 'None of its address pools is for VLAN 100.'],
    'only VLANs' => [null, 200, 'No bridge on pve2 has an address pool for this server. Attach one in IPAM.', 'Its address pools are only for servers on a VLAN.'],
    'none at all' => [null, null, 'No bridge on pve2 has an address pool for this server. Attach one in IPAM.', 'No address pool is attached to it.'],
]);

it('refuses new addresses on a node that cannot keep cloud-init from resetting the guest', function (): void {
    fakeMigrationPreflight();
    $pool = AddressBlockGroup::factory()->create(['name' => 'Rack B']);
    $block = AddressBlock::factory()->for($pool, 'addressBlockGroup')
        ->create(['base_ip' => '198.51.100.0', 'gateway' => '198.51.100.1', 'prefix_length_from' => 24, 'prefix_length_to' => 32]);
    Address::factory()->for($block)->create(['ip' => '198.51.100.20', 'server_id' => null]);
    $bridge = NetworkInterface::create(['node_id' => $this->target->id, 'name' => 'vmbr1']);
    $bridge->addressBlockGroups()->attach($pool->id);
    $this->target->storages()->update(['pve_content' => 'images']);

    expect($this->service->plan($this->server)->candidates[0])
        ->disposition->toBe(MigrationDisposition::Blocked)
        ->blockedReason->toContain('pve2 has no storage with the Snippets content type');
});

it('does not offer qm migrate inside a cluster whose members are in doubt', function (): void {
    fakeMigrationPreflight();
    $bridge = NetworkInterface::create(['node_id' => $this->target->id, 'name' => 'vmbr0']);
    $bridge->addressBlockGroups()->attach($this->pool->id);
    $this->cluster->raiseFlag(ClusterFlagReason::DISJOINT_MEMBERS, ['reported' => ['pve2'], 'recorded' => ['pve1']]);

    expect($this->service->plan($this->server->fresh())->candidates[0])
        ->disposition->toBe(MigrationDisposition::Blocked)
        ->blockedReason->toContain('pve2 may be in another cluster');
});
