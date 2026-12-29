<?php

use App\Enums\Audit\AuditEvent;
use App\Jobs\Server\SyncNetworkSettingsJob;
use App\Models\AddressBlock;
use App\Models\AddressBlockGroup;
use App\Models\AddressBlockGroupToInterface;
use App\Models\AuditLog;
use App\Models\NetworkInterface;
use App\Models\Node;
use App\Models\Server;
use App\Models\User;
use App\Models\Vlan;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    $this->user = User::factory()->create([
        'is_root_admin' => true,
    ]);
    $this->node = Node::factory()->create();
    $this->interface = NetworkInterface::create([
        'node_id' => $this->node->id,
        'name' => 'vmbr0',
    ]);
});

it('counts the servers attached to each interface', function (): void {
    Server::factory()->count(2)->for($this->node)->create([
        'network_interface_id' => $this->interface->id,
    ]);
    // On the same node but on no bridge — must not be counted.
    Server::factory()->for($this->node)->create();

    $empty = NetworkInterface::create([
        'node_id' => $this->node->id,
        'name' => 'vmbr1',
    ]);

    $response = $this->actingAs($this->user)->getJson(
        "/api/admin/nodes/{$this->node->id}/network-interfaces",
    );

    $response->assertOk();
    expect(collect($response->json('data'))->pluck('servers_count', 'id')->all())
        ->toBe([
            $this->interface->id => 2,
            $empty->id => 0,
        ]);
});

it('lists the interfaces in the order they were added', function (): void {
    $second = NetworkInterface::create(['node_id' => $this->node->id, 'name' => 'vmbr1']);
    // Postgres writes a changed row to a new place in the table.
    $this->interface->update(['description' => 'Uplink']);

    $this->actingAs($this->user)
        ->getJson("/api/admin/nodes/{$this->node->id}/network-interfaces")
        ->assertJsonPath('data.*.id', [$this->interface->id, $second->id]);
});

it('returns a zero count for a freshly created interface', function (): void {
    $response = $this->actingAs($this->user)->postJson(
        "/api/admin/nodes/{$this->node->id}/network-interfaces",
        ['name' => 'vmbr2', 'is_vlan_aware' => false],
    );

    $response->assertCreated()->assertJsonPath('data.servers_count', 0);
});

it('creates an interface that is not vlan-aware when the field is left out', function (): void {
    $response = $this->actingAs($this->user)->postJson(
        "/api/admin/nodes/{$this->node->id}/network-interfaces",
        ['name' => 'vmbr2'],
    );

    $response->assertCreated()
        ->assertJsonPath('data.is_vlan_aware', false)
        ->assertJsonPath('data.vlan_tag', null)
        ->assertJsonPath('data.vlans', []);
    expect(NetworkInterface::find($response->json('data.id'))->is_vlan_aware)->toBeFalse();
});

it('lists declared and undeclared vlans together', function (): void {
    $trunk = NetworkInterface::factory()->for($this->node)->trunk(100)->create();
    Vlan::factory()->for($trunk, 'networkInterface')->create(['tag' => 205, 'name' => 'Customer A']);
    // Declared but empty — the case that made a fresh trunk look broken.
    Vlan::factory()->for($trunk, 'networkInterface')->create(['tag' => 400, 'name' => 'Reserved']);

    Server::factory()->for($this->node)->create([
        'network_interface_id' => $trunk->id,
        'vlan_tag' => 205,
    ]);
    // Inherits the bridge default, which nothing declared.
    Server::factory()->for($this->node)->create([
        'network_interface_id' => $trunk->id,
        'vlan_tag' => null,
    ]);
    // Carries a tag nobody wrote down.
    Server::factory()->for($this->node)->create([
        'network_interface_id' => $trunk->id,
        'vlan_tag' => 999,
    ]);

    $response = $this->actingAs($this->user)->getJson(
        "/api/admin/nodes/{$this->node->id}/network-interfaces",
    );

    $vlans = collect($response->assertOk()->json('data'))
        ->firstWhere('id', $trunk->id)['vlans'];

    expect(collect($vlans)->map(fn ($vlan) => [
        $vlan['tag'], $vlan['servers_count'], $vlan['id'] !== null,
    ])->all())->toBe([
        [100, 1, false],  // in use via inheritance, undeclared
        [205, 1, true],   // declared and in use
        [400, 0, true],   // declared, unused
        [999, 1, false],  // in use, undeclared
    ]);
});

it('reports no vlans for a bridge that does not trunk', function (): void {
    $response = $this->actingAs($this->user)->getJson(
        "/api/admin/nodes/{$this->node->id}/network-interfaces",
    );

    $response->assertOk()->assertJsonPath('data.0.vlans', []);
});

it('counts the address pools attached to an interface', function (): void {
    $pool = AddressBlockGroup::factory()->create();
    AddressBlockGroupToInterface::create([
        'address_block_group_id' => $pool->id,
        'network_interface_id' => $this->interface->id,
    ]);

    $response = $this->actingAs($this->user)->getJson(
        "/api/admin/nodes/{$this->node->id}/network-interfaces",
    );

    $response->assertOk()->assertJsonPath('data.0.address_pools_count', 1);
});

it('lists the ip ranges of the pools attached to an interface', function (): void {
    $pool = AddressBlockGroup::factory()->create();
    $other = AddressBlockGroup::factory()->create();
    foreach ([$pool, $other] as $group) {
        AddressBlockGroupToInterface::create([
            'address_block_group_id' => $group->id,
            'network_interface_id' => $this->interface->id,
        ]);
    }
    AddressBlock::factory()->for($pool, 'addressBlockGroup')->create([
        'base_ip' => '2001:db8::', 'prefix_length_from' => 64, 'prefix_length_to' => 128,
    ]);
    AddressBlock::factory()->for($pool, 'addressBlockGroup')->create([
        'base_ip' => '203.0.113.0', 'prefix_length_from' => 24, 'prefix_length_to' => 32,
    ]);
    AddressBlock::factory()->for($other, 'addressBlockGroup')->create([
        'base_ip' => '198.51.100.0', 'prefix_length_from' => 25, 'prefix_length_to' => 32,
    ]);

    $this->actingAs($this->user)
        ->getJson("/api/admin/nodes/{$this->node->id}/network-interfaces")
        ->assertOk()
        ->assertJsonPath('data.0.ip_ranges', ['198.51.100.0/25', '203.0.113.0/24', '2001:db8::/64']);
});

it('drops declared vlans when an admin turns off VLAN-aware on a bridge Proxmox does not list', function (): void {
    $trunk = NetworkInterface::factory()->for($this->node)->trunk(100)->create();
    Vlan::factory()->for($trunk, 'networkInterface')->create(['tag' => 205]);
    fakeNodeBridges([['iface' => 'vmbr0']]);

    $response = $this->actingAs($this->user)->putJson(
        "/api/admin/nodes/{$this->node->id}/network-interfaces/{$trunk->id}",
        ['name' => $trunk->name, 'is_vlan_aware' => false],
    );

    // Nothing can resolve to them any more — the sync forces a null tag on
    // every server here, which this endpoint also clears.
    $response->assertOk()->assertJsonPath('data.vlans', []);
    expect(Vlan::query()->count())->toBe(0);
});

/**
 * The client merges the update response straight into its cached list, so an
 * edit that omitted the count would blank out the servers already on the
 * bridge until the next refetch.
 */
it('keeps the count on the update response', function (): void {
    Server::factory()->count(3)->for($this->node)->create([
        'network_interface_id' => $this->interface->id,
    ]);

    $response = $this->actingAs($this->user)->putJson(
        "/api/admin/nodes/{$this->node->id}/network-interfaces/{$this->interface->id}",
        ['name' => 'vmbr0', 'description' => 'Primary bridge'],
    );

    $response->assertOk()->assertJsonPath('data.servers_count', 3);
});

it('records only the fields an interface update changed', function (): void {
    $this->travel(5)->seconds();

    $this->actingAs($this->user)->putJson(
        "/api/admin/nodes/{$this->node->id}/network-interfaces/{$this->interface->id}",
        ['name' => 'vmbr0', 'description' => 'Primary bridge'],
    )->assertOk();

    expect(AuditLog::query()->forEvent(AuditEvent::ADMIN_NODE_INTERFACE_UPDATED)->sole()->properties['changed'])
        ->toBe(['description']);
});

it('lists the bridges the node reports', function (): void {
    Http::fake([
        '*/network*' => Http::response([
            'data' => [
                [
                    'iface' => 'vmbr0',
                    'type' => 'bridge',
                    'active' => 1,
                    'cidr' => '203.0.113.10/24',
                    'gateway' => '203.0.113.1',
                    'bridge_ports' => 'nic0',
                    'comments' => "Uplink\n",
                ],
                ['iface' => 'natnet', 'type' => 'vnet', 'active' => 1],
                ['iface' => 'vmbr2', 'type' => 'bridge', 'bridge_vlan_aware' => 1],
                // Not something a guest attaches to; PVE shouldn't send it for
                // `any_bridge`, and the list must not show it if it does.
                ['iface' => 'nic0', 'type' => 'eth', 'active' => 1],
            ],
        ]),
    ]);

    $response = $this->actingAs($this->user)->getJson(
        "/api/admin/nodes/{$this->node->id}/network-interfaces/proxmox",
    );

    $response->assertOk();
    expect($response->json('data'))->toBe([
        [
            'name' => 'natnet',
            'kind' => 'sdn',
            'is_vlan_aware' => false,
            'allowed_vlan_tags' => null,
            'is_active' => true,
            'cidr' => null,
            'cidr6' => null,
            'gateway' => null,
            'comment' => null,
        ],
        [
            'name' => 'vmbr0',
            'kind' => 'linux',
            'is_vlan_aware' => false,
            'allowed_vlan_tags' => null,
            'is_active' => true,
            'cidr' => '203.0.113.10/24',
            'cidr6' => null,
            'gateway' => '203.0.113.1',
            'comment' => 'Uplink',
        ],
        [
            'name' => 'vmbr2',
            'kind' => 'linux',
            'is_vlan_aware' => true,
            // No `bridge_vids`: Proxmox's own default.
            'allowed_vlan_tags' => '2-4094',
            'is_active' => false,
            'cidr' => null,
            'cidr6' => null,
            'gateway' => null,
            'comment' => null,
        ],
    ]);

    Http::assertSent(fn ($request) => str_contains($request->url(), '/network?type=any_bridge'));
});

it('takes the VLAN settings of a bridge the node lists from Proxmox', function (): void {
    fakeNodeBridges([
        ['iface' => 'vmbr5', 'bridge_vlan_aware' => 1, 'bridge_vids' => '100-200 10 20'],
    ]);

    $response = $this->actingAs($this->user)->postJson(
        "/api/admin/nodes/{$this->node->id}/network-interfaces",
        ['name' => 'vmbr5', 'vlan_tag' => 150],
    );

    $response->assertCreated()
        ->assertJsonPath('data.is_vlan_aware', true)
        ->assertJsonPath('data.allowed_vlan_tags', '10,20,100-200')
        ->assertJsonPath('data.vlan_tag', 150);
});

it('refuses a VLAN-aware setting that Proxmox contradicts', function (): void {
    fakeNodeBridges([['iface' => 'vmbr5']]);

    $this->actingAs($this->user)
        ->postJson(
            "/api/admin/nodes/{$this->node->id}/network-interfaces",
            ['name' => 'vmbr5', 'is_vlan_aware' => true],
        )
        ->assertJsonValidationErrors([
            'is_vlan_aware' => 'vmbr5 isn’t VLAN-aware in Proxmox. Turn on VLAN aware for it in Proxmox, then try again.',
        ]);

    expect(NetworkInterface::query()->where('name', 'vmbr5')->exists())->toBeFalse();
});

it('keeps the admin’s VLAN setting for a bridge the node does not list', function (): void {
    fakeNodeBridges([['iface' => 'vmbr0']]);

    $this->actingAs($this->user)
        ->postJson(
            "/api/admin/nodes/{$this->node->id}/network-interfaces",
            ['name' => 'vmbr9', 'is_vlan_aware' => true, 'vlan_tag' => 300],
        )
        ->assertCreated()
        ->assertJsonPath('data.is_vlan_aware', true)
        ->assertJsonPath('data.allowed_vlan_tags', '2-4094')
        ->assertJsonPath('data.vlan_tag', 300);
});

it('refuses a default tag the bridge does not allow', function (): void {
    $trunk = NetworkInterface::factory()->for($this->node)->trunk()->create(['name' => 'vmbr5']);
    fakeNodeBridges([
        ['iface' => 'vmbr5', 'bridge_vlan_aware' => 1, 'bridge_vids' => '10 20 100-200'],
    ]);

    $this->actingAs($this->user)
        ->putJson(
            "/api/admin/nodes/{$this->node->id}/network-interfaces/{$trunk->id}",
            ['name' => 'vmbr5', 'vlan_tag' => 300],
        )
        ->assertJsonValidationErrors([
            'vlan_tag' => 'vmbr5 only allows VLAN tags 10, 20 and 100–200 in Proxmox.',
        ]);
});

it('brings the saved interfaces up to date when the node’s bridges are read', function (): void {
    $trunk = NetworkInterface::factory()->for($this->node)->trunk(100)->create(['name' => 'vmbr5']);
    $narrowed = NetworkInterface::factory()->for($this->node)->trunk()->create(['name' => 'vmbr6']);
    Vlan::factory()->for($trunk, 'networkInterface')->create(['tag' => 205]);
    Vlan::factory()->for($narrowed, 'networkInterface')->create(['tag' => 15]);
    Vlan::factory()->for($narrowed, 'networkInterface')->create(['tag' => 30]);
    $server = Server::factory()->for($this->node)->create([
        'network_interface_id' => $trunk->id,
        'vlan_tag' => 205,
    ]);

    fakeNodeBridges([
        ['iface' => 'vmbr0', 'bridge_vlan_aware' => 1],
        ['iface' => 'vmbr5'],
        ['iface' => 'vmbr6', 'bridge_vlan_aware' => 1, 'bridge_vids' => '10-20'],
    ]);

    $this->actingAs($this->user)
        ->getJson("/api/admin/nodes/{$this->node->id}/network-interfaces/proxmox")
        ->assertOk();

    expect($this->interface->refresh())
        ->is_vlan_aware->toBeTrue()
        ->allowed_vlan_tags->toBe('2-4094');
    expect($trunk->refresh())
        ->is_vlan_aware->toBeFalse()
        ->vlan_tag->toBe(100);
    expect($narrowed->refresh()->allowed_vlan_tags)->toBe('10-20');

    // Nothing the servers are on is cleared, and no guest NIC is rewritten.
    expect($server->refresh()->vlan_tag)->toBe(205)
        ->and(Vlan::query()->count())->toBe(3);
    Queue::assertNotPushed(SyncNetworkSettingsJob::class);

    $interfaces = collect(
        $this->actingAs($this->user)
            ->getJson("/api/admin/nodes/{$this->node->id}/network-interfaces")
            ->assertOk()
            ->json('data'),
    )->keyBy('name');

    expect(collect($interfaces['vmbr5']['vlans'])->map(fn ($vlan) => [$vlan['tag'], $vlan['servers_count'], $vlan['is_allowed']])->all())
        ->toBe([[205, 1, false]])
        ->and(collect($interfaces['vmbr6']['vlans'])->map(fn ($vlan) => [$vlan['tag'], $vlan['is_allowed']])->all())
        ->toBe([[15, true], [30, false]]);
});

it('keeps the default tag when a bridge Proxmox stopped reporting as VLAN-aware is saved', function (): void {
    $trunk = NetworkInterface::factory()->for($this->node)->trunk(100)->create(['name' => 'vmbr5']);
    $server = Server::factory()->for($this->node)->create([
        'network_interface_id' => $trunk->id,
        'vlan_tag' => 205,
    ]);
    fakeNodeBridges([['iface' => 'vmbr5']]);

    $this->actingAs($this->user)
        ->putJson(
            "/api/admin/nodes/{$this->node->id}/network-interfaces/{$trunk->id}",
            ['name' => 'vmbr5', 'description' => 'Uplink', 'vlan_tag' => null],
        )
        ->assertOk()
        ->assertJsonPath('data.is_vlan_aware', false);

    expect($trunk->refresh()->vlan_tag)->toBe(100)
        ->and($server->refresh()->vlan_tag)->toBe(205);
    Queue::assertNotPushed(SyncNetworkSettingsJob::class);
});
