<?php

use App\Models\Address;
use App\Models\AddressBlock;
use App\Models\AddressBlockGroup;
use App\Models\NetworkInterface;
use App\Models\Node;
use App\Models\Server;
use App\Models\User;
use App\Services\Addresses\AddressAllocationService;
use App\Services\Addresses\AddressAvailabilityService;
use App\Services\Addresses\AddressReachabilityService;
use Illuminate\Support\Facades\DB;

/**
 * On a VLAN-aware bridge each VLAN is its own network. A pool attached for one VLAN only gives
 * addresses to servers on that VLAN; one attached for any VLAN gives them to every server there.
 */
beforeEach(function () {
    $this->admin = User::factory()->create(['is_root_admin' => true]);
    $this->node = Node::factory()->create();
    $this->bridge = NetworkInterface::create(['node_id' => $this->node->id, 'name' => 'vmbr0', 'is_vlan_aware' => true]);

    $this->vlan10 = AddressBlockGroup::factory()->create(['name' => 'VLAN 10']);
    AddressBlock::factory()->for($this->vlan10)->create(['base_ip' => '10.10.0.0', 'gateway' => null, 'prefix_length_from' => 29, 'prefix_length_to' => 32]);
    $this->vlan20 = AddressBlockGroup::factory()->create(['name' => 'VLAN 20']);
    AddressBlock::factory()->for($this->vlan20)->create(['base_ip' => '10.20.0.0', 'gateway' => null, 'prefix_length_from' => 29, 'prefix_length_to' => 32]);

    $attach = fn (AddressBlockGroup $pool, ?int $tag) => $this->actingAs($this->admin)
        ->postJson("/api/admin/address-block-groups/{$pool->id}/nodes", ['network_interface_id' => $this->bridge->id, 'vlan_tag' => $tag])
        ->assertNoContent();

    $attach($this->vlan10, 10);
    $attach($this->vlan20, 20);
});

it('allocates from the pool for the server\'s VLAN only', function () {
    foreach ([$this->vlan10, $this->vlan20] as $pool) {
        $block = $pool->addressBlocks()->first();
        foreach ([2, 3] as $host) {
            Address::factory()->for($block)->create(['ip' => preg_replace('/\.0$/', ".{$host}", $block->base_ip)]);
        }
    }

    $allocated = DB::transaction(fn () => app(AddressAllocationService::class)->handle($this->bridge->id, 2, 0, 20));

    expect($allocated->pluck('ip')->every(fn (string $ip) => str_starts_with($ip, '10.20.0.')))->toBeTrue();

    // Untagged, with no default tag on the bridge: neither pool serves it.
    expect(app(AddressAvailabilityService::class)->hasSufficientAddresses($this->bridge->id, 1, 0))->toBeFalse();

    // The bridge's default tag stands in for a server with none.
    $this->bridge->update(['vlan_tag' => 10]);
    expect(app(AddressAvailabilityService::class)->hasSufficientAddresses($this->bridge->id, 1, 0))->toBeTrue();
});

it('treats an address from another VLAN\'s pool as unreachable', function () {
    $address = Address::factory()->for($this->vlan10->addressBlocks()->first())->create(['ip' => '10.10.0.3']);
    $reachability = app(AddressReachabilityService::class);

    expect($reachability->isReachableVia($address, $this->bridge->id, 10))->toBeTrue()
        ->and($reachability->isReachableVia($address, $this->bridge->id, 20))->toBeFalse();

    $server = Server::factory()->for($this->node)->create(['network_interface_id' => $this->bridge->id, 'vlan_tag' => 20]);
    $address->update(['server_id' => $server->id, 'state' => 'assigned']);

    expect($reachability->unreachableGroupsFor($server, $this->bridge)->pluck('name')->all())->toBe(['VLAN 10']);
});

it('lists only the addresses a server on that VLAN can take', function () {
    Address::factory()->for($this->vlan10->addressBlocks()->first())->create(['ip' => '10.10.0.3']);
    Address::factory()->for($this->vlan20->addressBlocks()->first())->create(['ip' => '10.20.0.3']);

    $this->actingAs($this->admin)
        ->getJson("/api/admin/nodes/{$this->node->id}/addresses?filter[network_interface_id]={$this->bridge->id}&filter[vlan_tag]=20")
        ->assertOk()
        ->assertJsonPath('data.*.ip', ['10.20.0.3']);
});

it('says which VLAN a pool is kept to, and keeps a VLAN off a bridge that isn\'t VLAN-aware', function () {
    $this->actingAs($this->admin)
        ->getJson("/api/admin/address-block-groups/{$this->vlan10->id}/nodes")
        ->assertOk()
        ->assertJsonPath('data.0.poolVlanTag', 10);

    $plain = NetworkInterface::create(['node_id' => $this->node->id, 'name' => 'vmbr1']);

    $this->actingAs($this->admin)
        ->postJson("/api/admin/address-block-groups/{$this->vlan10->id}/nodes", ['network_interface_id' => $plain->id, 'vlan_tag' => 10])
        ->assertJsonValidationErrorFor('vlan_tag');
});

it('won\'t move a server onto a VLAN its addresses don\'t come from', function () {
    fakeProxmox();
    $this->bridge->vlans()->createMany([['tag' => 10], ['tag' => 20]]);
    [$_owner, $_node, $server] = createServerModel();
    $server->update(['node_id' => $this->node->id, 'network_interface_id' => $this->bridge->id, 'vlan_tag' => 10]);
    Address::factory()->for($this->vlan10->addressBlocks()->first())->create(['ip' => '10.10.0.3', 'server_id' => $server->id, 'state' => 'assigned']);

    $this->actingAs($this->admin)
        ->patchJson("/api/admin/servers/{$server->uuid}/settings/build", [
            'cpu' => $server->cpu,
            'memory' => $server->memory,
            'disk' => $server->disk,
            'backup_count_limit' => $server->backup_count_limit,
            'backup_size_limit' => $server->backup_size_limit,
            'bandwidth_limit' => $server->bandwidth_limit,
            'network_interface_id' => $this->bridge->id,
            'vlan_tag' => 20,
        ])
        ->assertJsonValidationErrors(['vlan_tag' => "The server's addresses come from VLAN 10, which isn't on this network interface and VLAN."]);
});
