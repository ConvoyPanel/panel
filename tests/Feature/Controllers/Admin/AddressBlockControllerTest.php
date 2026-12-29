<?php

use App\Actions\Ipam\GenerateAddressesAction;
use App\Enums\Audit\AuditEvent;
use App\Enums\Network\AddressState;
use App\Jobs\Server\BatchSyncNetworkSettingsJob;
use App\Models\Address;
use App\Models\AddressBlock;
use App\Models\AddressBlockGroup;
use App\Models\AuditLog;
use App\Models\NetworkInterface;
use App\Models\Node;
use Illuminate\Support\Facades\Bus;

it('records only the fields an address block update changed', function (): void {
    $group = AddressBlockGroup::factory()->create();
    $block = AddressBlock::factory()->for($group)->create([
        'name' => 'Before',
        'base_ip' => '192.0.2.0',
        'gateway' => '192.0.2.1',
        'prefix_length_from' => 24,
        'prefix_length_to' => 32,
    ]);

    $this->travel(5)->seconds();

    $this->actingAs(admin())
        ->putJson("/api/admin/address-block-groups/{$group->id}/address-blocks/{$block->id}", [
            'name' => 'After',
            'description' => $block->description,
            'base_ip' => '192.0.2.0',
            'gateway' => '192.0.2.1',
            'mac_address' => $block->mac_address,
            'prefix_length_from' => 24,
            'prefix_length_to' => 32,
        ])
        ->assertOk();

    expect(AuditLog::query()->forEvent(AuditEvent::ADMIN_ADDRESS_BLOCK_UPDATED)->sole()->properties['changed'])
        ->toBe(['name']);
});

/** The PUT body for a block, with overrides. */
function addressBlockPayload(AddressBlock $block, array $overrides = []): array
{
    return array_merge([
        'name' => $block->name,
        'description' => $block->description,
        'base_ip' => $block->base_ip,
        'gateway' => $block->gateway,
        'mac_address' => $block->mac_address,
        'prefix_length_from' => $block->prefix_length_from,
        'prefix_length_to' => $block->prefix_length_to,
    ], $overrides);
}

it('hands a block\'s MAC out uppercase and colon-separated, however it was typed', function (): void {
    $group = AddressBlockGroup::factory()->create();
    $block = AddressBlock::factory()->for($group)->create([
        'base_ip' => '192.0.2.0',
        'gateway' => '192.0.2.1',
        'prefix_length_from' => 24,
        'prefix_length_to' => 32,
    ]);

    $this->actingAs(admin())
        ->putJson(
            "/api/admin/address-block-groups/{$group->id}/address-blocks/{$block->id}",
            addressBlockPayload($block, ['mac_address' => 'bc-24-11-87-bf-59']),
        )
        ->assertOk()
        ->assertJsonPath('data.mac_address', 'BC:24:11:87:BF:59');

    expect($block->fresh()->mac_address)->toBe('BC:24:11:87:BF:59')
        // A macaddr, which Postgres prints lowercase.
        ->and(AddressBlock::query()->toBase()->where('id', $block->id)->value('mac_address'))
        ->toBe('bc:24:11:87:bf:59');
});

it('finds a block by its MAC in any case', function (): void {
    $group = AddressBlockGroup::factory()->create();
    AddressBlock::factory()->for($group)->create(['mac_address' => 'BC:24:11:87:BF:59']);

    $this->actingAs(admin())
        ->getJson("/api/admin/address-block-groups/{$group->id}/address-blocks?filter[mac_address]=bc:24:11:87:bf:59")
        ->assertOk()
        ->assertJsonCount(1, 'data');

    $this->actingAs(admin())
        ->getJson("/api/admin/address-block-groups/{$group->id}/address-blocks?filter[*]=bc-24-11-87-bf-59")
        ->assertOk()
        ->assertJsonCount(1, 'data');
});

it('syncs the block\'s servers when its MAC changes', function (): void {
    Bus::fake([BatchSyncNetworkSettingsJob::class]);
    $group = AddressBlockGroup::factory()->create();
    $block = AddressBlock::factory()->for($group)->create([
        'base_ip' => '192.0.2.0',
        'gateway' => '192.0.2.1',
        'prefix_length_from' => 24,
        'prefix_length_to' => 32,
        'mac_address' => 'BC:24:11:87:BF:59',
    ]);

    $this->actingAs(admin())
        ->putJson(
            "/api/admin/address-block-groups/{$group->id}/address-blocks/{$block->id}",
            addressBlockPayload($block, ['mac_address' => 'bc:24:11:87:bf:5a']),
        )
        ->assertOk();

    Bus::assertDispatched(BatchSyncNetworkSettingsJob::class);
});

it('does not sync the block\'s servers when its MAC is only retyped in another case', function (): void {
    Bus::fake([BatchSyncNetworkSettingsJob::class]);
    $group = AddressBlockGroup::factory()->create();
    $block = AddressBlock::factory()->for($group)->create([
        'base_ip' => '192.0.2.0',
        'gateway' => '192.0.2.1',
        'prefix_length_from' => 24,
        'prefix_length_to' => 32,
        'mac_address' => 'BC:24:11:87:BF:59',
    ]);

    $this->actingAs(admin())
        ->putJson(
            "/api/admin/address-block-groups/{$group->id}/address-blocks/{$block->id}",
            addressBlockPayload($block, ['name' => 'Renamed', 'mac_address' => 'bc:24:11:87:bf:59']),
        )
        ->assertOk();

    Bus::assertNotDispatched(BatchSyncNetworkSettingsJob::class);
});

it('searches blocks by name, MAC or address', function (string $search): void {
    $group = AddressBlockGroup::factory()->create();
    AddressBlock::factory()->for($group)->create([
        'name' => 'Public',
        'base_ip' => '192.0.2.0',
        'gateway' => '192.0.2.1',
        'prefix_length_from' => 24,
        'prefix_length_to' => 32,
        'mac_address' => 'BC:24:11:87:BF:59',
    ]);

    $this->actingAs(admin())
        ->getJson("/api/admin/address-block-groups/{$group->id}/address-blocks?filter[*]=".urlencode($search))
        ->assertOk()
        ->assertJsonCount(1, 'data');
})->with(['publ', 'bc:24:11:87:bf:59', '192.0.2.1']);

it('filters blocks by base IP or gateway', function (string $filter, string $value): void {
    $group = AddressBlockGroup::factory()->create();
    AddressBlock::factory()->for($group)->create([
        'base_ip' => '192.0.2.0',
        'gateway' => '192.0.2.1',
        'prefix_length_from' => 24,
        'prefix_length_to' => 32,
    ]);

    $this->actingAs(admin())
        ->getJson("/api/admin/address-block-groups/{$group->id}/address-blocks?filter[{$filter}]=".urlencode($value))
        ->assertOk()
        ->assertJsonCount(1, 'data');
    $this->getJson("/api/admin/address-block-groups/{$group->id}/address-blocks?filter[{$filter}]=192.0.2.9")->assertJsonCount(0, 'data');
    $this->getJson("/api/admin/address-block-groups/{$group->id}/address-blocks?filter[{$filter}]=notip")
        ->assertJsonValidationErrors(["filter.{$filter}" => 'This filter takes an IP address.']);
})->with([
    'base IP' => ['base_ip', '192.0.2.0'],
    'gateway' => ['gateway', '192.0.2.1'],
]);

/** 2001:db8::/120 handed out as /128s, holding 2001:db8::10, given to a server when ASSIGNED. */
function ipv6Block(bool $assigned = false): array
{
    $group = AddressBlockGroup::factory()->create();
    $block = AddressBlock::factory()->for($group)->create([
        'base_ip' => '2001:db8::',
        'gateway' => null,
        'mac_address' => null,
        'prefix_length_from' => 120,
        'prefix_length_to' => 128,
    ]);
    $address = Address::factory()->create([
        'address_block_id' => $block->id,
        'ip' => '2001:db8::10',
        'prefix_length' => 128,
        'server_id' => $assigned ? createServerModel()[2]->id : null,
    ]);

    return [$group, $block, $address];
}

// It was compared as text: the edit was refused as a move when an address was
// assigned, and otherwise deleted the free addresses as if the block had moved.
it('treats an IPv6 base IP typed another way as unchanged', function (bool $assigned): void {
    [$group, $block, $address] = ipv6Block($assigned);

    $this->actingAs(admin())
        ->putJson(
            "/api/admin/address-block-groups/{$group->id}/address-blocks/{$block->id}",
            addressBlockPayload($block, ['name' => 'Renamed', 'base_ip' => '2001:0DB8:0000:0000:0000:0000:0000:0000']),
        )
        ->assertOk()
        ->assertJsonPath('data.base_ip', '2001:db8::');

    expect(Address::query()->whereKey($address->id)->exists())->toBeTrue()
        ->and(AuditLog::query()->forEvent(AuditEvent::ADMIN_ADDRESS_BLOCK_UPDATED)->sole()->properties['changed'])
        ->toBe(['name']);
})->with([
    'with no address assigned' => false,
    'with an address assigned' => true,
]);

it('still refuses to move a block with assigned addresses to another network', function (): void {
    [$group, $block] = ipv6Block(assigned: true);

    $this->actingAs(admin())
        ->putJson(
            "/api/admin/address-block-groups/{$group->id}/address-blocks/{$block->id}",
            addressBlockPayload($block, ['base_ip' => '2001:db8:1::']),
        )
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['base_ip']);
});

it('still clears a block\'s free addresses when it moves to another network', function (): void {
    [$group, $block, $address] = ipv6Block();

    $this->actingAs(admin())
        ->putJson(
            "/api/admin/address-block-groups/{$group->id}/address-blocks/{$block->id}",
            addressBlockPayload($block, ['base_ip' => '2001:db8:1::']),
        )
        ->assertOk();

    expect(Address::query()->whereKey($address->id)->exists())->toBeFalse();
});

it('refuses a base IP that isn\'t an address, rather than failing', function (string $method, array $body): void {
    $group = AddressBlockGroup::factory()->create();
    $block = AddressBlock::factory()->for($group)->create([
        'base_ip' => '192.0.2.0',
        'gateway' => null,
        'prefix_length_from' => 24,
        'prefix_length_to' => 32,
    ]);
    $url = "/api/admin/address-block-groups/{$group->id}/address-blocks";

    $response = $method === 'post'
        ? $this->actingAs(admin())->postJson($url, [...addressBlockPayload($block), 'version' => 'ipv4', ...$body])
        : $this->actingAs(admin())->putJson("{$url}/{$block->id}", array_merge(addressBlockPayload($block), $body));

    $response->assertUnprocessable()->assertJsonValidationErrors(['base_ip']);
})->with([
    'created with junk' => ['post', ['base_ip' => 'garbage']],
    'edited with junk' => ['put', ['base_ip' => 'garbage']],
    'edited with none' => ['put', ['base_ip' => null]],
]);

it('sorts blocks by each sortable column', function (string $sort, array $expected): void {
    $group = AddressBlockGroup::factory()->create();
    $blocks = [
        // 8 units, 3 of the 6 usable in use: 50%.
        'half' => AddressBlock::factory()->for($group)->create([
            'name' => 'Charlie', 'base_ip' => '10.0.0.0', 'gateway' => '10.0.0.1',
            'prefix_length_from' => 29, 'prefix_length_to' => 32,
        ]),
        // 4 units, both usable ones in use: 100%. Shown by its description.
        'full' => AddressBlock::factory()->for($group)->create([
            'name' => null, 'description' => 'Alpha', 'base_ip' => '192.0.2.0', 'gateway' => '192.0.2.1',
            'prefix_length_from' => 30, 'prefix_length_to' => 32,
        ]),
        // On demand: no share to sort by.
        'sparse' => AddressBlock::factory()->ipv6()->for($group)->create([
            'name' => 'Bravo', 'base_ip' => '2001:db8::', 'gateway' => null,
            'prefix_length_from' => 32, 'prefix_length_to' => 64,
        ]),
        // 16 units, nothing generated. No label.
        'empty' => AddressBlock::factory()->for($group)->create([
            'name' => null, 'description' => null, 'base_ip' => '172.16.0.0', 'gateway' => '172.16.0.1',
            'prefix_length_from' => 28, 'prefix_length_to' => 32,
        ]),
    ];

    Address::factory()->for($blocks['half'], 'addressBlock')->systemReserved()->count(2)->create();
    Address::factory()->for($blocks['half'], 'addressBlock')->count(3)->create(['state' => AddressState::Assigned]);
    Address::factory()->for($blocks['half'], 'addressBlock')->count(3)->create();
    Address::factory()->for($blocks['full'], 'addressBlock')->systemReserved()->count(2)->create();
    Address::factory()->for($blocks['full'], 'addressBlock')->create(['state' => AddressState::Assigned]);
    Address::factory()->for($blocks['full'], 'addressBlock')->create(['state' => AddressState::Reserved]);
    foreach (range(1, 5) as $unit) {
        Address::factory()->for($blocks['sparse'], 'addressBlock')->create([
            'ip' => "2001:db8:0:{$unit}::", 'prefix_length' => 64, 'state' => AddressState::Assigned,
        ]);
    }

    $ids = $this->actingAs(admin())
        ->getJson("/api/admin/address-block-groups/{$group->id}/address-blocks?sort={$sort}")
        ->assertOk()
        ->json('data.*.id');

    expect($ids)->toBe(array_map(fn (string $key) => $blocks[$key]->id, $expected));
})->with([
    'name' => ['name', ['full', 'sparse', 'half', 'empty']],
    'name, descending' => ['-name', ['half', 'sparse', 'full', 'empty']],
    'block' => ['base_ip', ['half', 'empty', 'full', 'sparse']],
    'block, descending' => ['-base_ip', ['sparse', 'full', 'empty', 'half']],
    'units' => ['units', ['full', 'half', 'empty', 'sparse']],
    'units, descending' => ['-units', ['sparse', 'empty', 'half', 'full']],
    'in use' => ['in_use', ['half', 'full', 'empty', 'sparse']],
    'in use, descending' => ['-in_use', ['full', 'half', 'sparse', 'empty']],
]);

describe('a new block', function (): void {
    beforeEach(function (): void {
        $this->pool = AddressBlockGroup::factory()->create(['name' => 'public']);
        $this->add = fn (array $overrides = [], ?AddressBlockGroup $pool = null) => $this->actingAs(admin())->postJson(
            '/api/admin/address-block-groups/'.($pool ?? $this->pool)->id.'/address-blocks',
            [
                'name' => null,
                'description' => null,
                'version' => 'ipv4',
                'base_ip' => '203.0.113.0',
                'gateway' => '203.0.113.1',
                'mac_address' => null,
                'prefix_length_from' => 24,
                'prefix_length_to' => 32,
                ...$overrides,
            ],
        );
        // Attaches a pool to a bridge of a node.
        $this->attach = fn (AddressBlockGroup $pool, NetworkInterface $bridge, ?int $vlan = null) => $pool
            ->networkInterfaces()->attach($bridge->id, ['vlan_tag' => $vlan]);
    });

    it('has all its addresses, with the network, gateway and broadcast held back', function (): void {
        ($this->add)()
            ->assertSuccessful()
            ->assertJsonPath('data.capacity.generated_count', 256)
            ->assertJsonPath('data.capacity.system_count', 3)
            ->assertJsonPath('data.capacity.available_count', 253);
    });

    it('has them all in one go however many there are', function (): void {
        ($this->add)(['base_ip' => '10.200.0.0', 'gateway' => '10.200.0.1', 'prefix_length_from' => 16])
            ->assertSuccessful()
            ->assertJsonPath('data.capacity.generated_count', 65536);
    });

    it('is stored by its network address', function (): void {
        ($this->add)(['base_ip' => '203.0.113.7'])->assertJsonPath('data.base_ip', '203.0.113.0');
    });

    it('can have its gateway outside of it', function (): void {
        ($this->add)(['gateway' => '198.51.100.1'])->assertSuccessful();
    });

    it('is refused where another block in the pool has its addresses', function (string $base, int $prefix): void {
        ($this->add)()->assertSuccessful();

        ($this->add)(['base_ip' => $base, 'gateway' => null, 'prefix_length_from' => $prefix])
            ->assertJsonValidationErrors(['base_ip' => "{$base}/{$prefix} overlaps 203.0.113.0/24, which is already in this pool."]);
    })->with([
        'the same' => ['203.0.113.0', 24],
        'inside it' => ['203.0.113.128', 25],
        'around it' => ['203.0.112.0', 23],
    ]);

    it('is refused where a pool on the same node has its addresses', function (): void {
        $node = Node::factory()->create();
        $other = AddressBlockGroup::factory()->create(['name' => 'other']);
        ($this->attach)($this->pool, NetworkInterface::factory()->for($node)->create(['name' => 'vmbr0']));
        ($this->attach)($other, NetworkInterface::factory()->for($node)->create(['name' => 'vmbr1']));
        ($this->add)()->assertSuccessful();

        ($this->add)(pool: $other)
            ->assertJsonValidationErrors(['base_ip' => '203.0.113.0/24 overlaps 203.0.113.0/24 in the pool public, which is on the same node.']);

        // On another node it's another network.
        $elsewhere = AddressBlockGroup::factory()->create();
        ($this->attach)($elsewhere, NetworkInterface::factory()->for(Node::factory())->create());
        ($this->add)(pool: $elsewhere)->assertSuccessful();
    });

    it('can use a private range again on another VLAN of the node', function (): void {
        $bridge = NetworkInterface::factory()->for(Node::factory())->create(['is_vlan_aware' => true]);
        $vlan20 = AddressBlockGroup::factory()->create();
        $untagged = AddressBlockGroup::factory()->create();
        ($this->attach)($this->pool, $bridge, 10);
        ($this->attach)($vlan20, $bridge, 20);
        ($this->attach)($untagged, $bridge);
        $private = ['base_ip' => '10.0.0.0', 'gateway' => '10.0.0.1'];

        ($this->add)($private)->assertSuccessful();
        ($this->add)($private, $vlan20)->assertSuccessful();
        // This one serves VLAN 10 too.
        ($this->add)($private, $untagged)->assertJsonValidationErrorFor('base_ip');
    });

    it('can\'t come to a node or a pool that has its addresses', function (): void {
        $node = Node::factory()->create();
        $other = AddressBlockGroup::factory()->create(['name' => 'other']);
        $free = NetworkInterface::factory()->for($node)->create(['name' => 'vmbr1']);
        ($this->attach)($this->pool, NetworkInterface::factory()->for($node)->create(['name' => 'vmbr0']));
        ($this->add)()->assertSuccessful();
        $blockId = ($this->add)(pool: $other)->assertSuccessful()->json('data.id');

        $this->postJson("/api/admin/address-block-groups/{$other->id}/nodes", ['network_interface_id' => $free->id])
            ->assertJsonValidationErrors(['network_interface_id' => '203.0.113.0/24 overlaps 203.0.113.0/24 in the pool public, which is on this node.']);
        $this->postJson("/api/admin/address-block-groups/{$other->id}/address-blocks/{$blockId}/move", ['address_block_group_id' => $this->pool->id])
            ->assertJsonValidationErrorFor('address_block_group_id');

        // Attaching a pool again, to another VLAN say, is no overlap with itself.
        $this->postJson("/api/admin/address-block-groups/{$this->pool->id}/nodes", ['network_interface_id' => $free->id])->assertNoContent();
    });
});

it('creates the addresses again when a block\'s range changes', function (): void {
    $block = AddressBlock::factory()->for(AddressBlockGroup::factory())->create([
        'base_ip' => '192.0.2.0', 'gateway' => null, 'prefix_length_from' => 24, 'prefix_length_to' => 32,
    ]);
    $url = "/api/admin/address-block-groups/{$block->address_block_group_id}/address-blocks/{$block->id}";

    $this->actingAs(admin())->putJson($url, addressBlockPayload($block, ['prefix_length_from' => 28]))->assertOk();

    expect($block->addresses()->count())->toBe(16);
});

it('holds the new gateway back when it moves, and frees the old one', function (): void {
    $block = AddressBlock::factory()->for(AddressBlockGroup::factory())->create([
        'base_ip' => '192.0.2.0', 'gateway' => '192.0.2.1', 'prefix_length_from' => 29, 'prefix_length_to' => 32,
    ]);
    app(GenerateAddressesAction::class)->execute($block);
    $url = "/api/admin/address-block-groups/{$block->address_block_group_id}/address-blocks/{$block->id}";

    $this->actingAs(admin())->putJson($url, addressBlockPayload($block, ['gateway' => '192.0.2.6']))->assertOk();

    expect($block->addresses()->where('state', AddressState::Reserved)->orderBy('ip')->pluck('ip')->all())
        ->toBe(['192.0.2.0', '192.0.2.6', '192.0.2.7']);
});
