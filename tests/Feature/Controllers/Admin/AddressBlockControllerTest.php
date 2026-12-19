<?php

use App\Enums\Audit\AuditEvent;
use App\Enums\Network\AddressState;
use App\Jobs\Server\BatchSyncNetworkSettingsJob;
use App\Models\Address;
use App\Models\AddressBlock;
use App\Models\AddressBlockGroup;
use App\Models\AuditLog;
use Illuminate\Support\Facades\Bus;

it('records only the fields an address block update changed', function () {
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

it('hands a block\'s MAC out uppercase and colon-separated, however it was typed', function () {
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
        ->assertJsonPath('data.macAddress', 'BC:24:11:87:BF:59');

    expect($block->fresh()->mac_address)->toBe('BC:24:11:87:BF:59')
        // A macaddr, which Postgres prints lowercase.
        ->and(AddressBlock::query()->toBase()->where('id', $block->id)->value('mac_address'))
        ->toBe('bc:24:11:87:bf:59');
});

it('finds a block by its MAC in any case', function () {
    $group = AddressBlockGroup::factory()->create();
    AddressBlock::factory()->for($group)->create(['mac_address' => 'BC:24:11:87:BF:59']);

    $this->actingAs(admin())
        ->getJson("/api/admin/address-block-groups/{$group->id}/address-blocks?filter[mac_address]=bc:24:11:87:bf:59")
        ->assertOk()
        ->assertJsonCount(1, 'items');

    $this->actingAs(admin())
        ->getJson("/api/admin/address-block-groups/{$group->id}/address-blocks?filter[*]=bc-24-11-87-bf-59")
        ->assertOk()
        ->assertJsonCount(1, 'items');
});

it('syncs the block\'s servers when its MAC changes', function () {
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

it('does not sync the block\'s servers when its MAC is only retyped in another case', function () {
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

it('searches blocks by name, MAC or address', function (string $search) {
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
        ->assertJsonCount(1, 'items');
})->with(['publ', 'bc:24:11:87:bf:59', '192.0.2.1']);

it('filters blocks by base IP or gateway, and finds nothing for text that isn\'t an IP', function (string $filter, string $value, int $count) {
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
        ->assertJsonCount($count, 'items');
})->with([
    'base IP' => ['base_ip', '192.0.2.0', 1],
    'gateway' => ['gateway', '192.0.2.1', 1],
    'base IP, not an IP' => ['base_ip', 'notip', 0],
    'gateway, not an IP' => ['gateway', 'notip', 0],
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
it('treats an IPv6 base IP typed another way as unchanged', function (bool $assigned) {
    [$group, $block, $address] = ipv6Block($assigned);

    $this->actingAs(admin())
        ->putJson(
            "/api/admin/address-block-groups/{$group->id}/address-blocks/{$block->id}",
            addressBlockPayload($block, ['name' => 'Renamed', 'base_ip' => '2001:0DB8:0000:0000:0000:0000:0000:0000']),
        )
        ->assertOk()
        ->assertJsonPath('data.baseIp', '2001:db8::');

    expect(Address::query()->whereKey($address->id)->exists())->toBeTrue()
        ->and(AuditLog::query()->forEvent(AuditEvent::ADMIN_ADDRESS_BLOCK_UPDATED)->sole()->properties['changed'])
        ->toBe(['name']);
})->with([
    'with no address assigned' => false,
    'with an address assigned' => true,
]);

it('still refuses to move a block with assigned addresses to another network', function () {
    [$group, $block] = ipv6Block(assigned: true);

    $this->actingAs(admin())
        ->putJson(
            "/api/admin/address-block-groups/{$group->id}/address-blocks/{$block->id}",
            addressBlockPayload($block, ['base_ip' => '2001:db8:1::']),
        )
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['base_ip']);
});

it('still clears a block\'s free addresses when it moves to another network', function () {
    [$group, $block, $address] = ipv6Block();

    $this->actingAs(admin())
        ->putJson(
            "/api/admin/address-block-groups/{$group->id}/address-blocks/{$block->id}",
            addressBlockPayload($block, ['base_ip' => '2001:db8:1::']),
        )
        ->assertOk();

    expect(Address::query()->whereKey($address->id)->exists())->toBeFalse();
});

it('refuses a base IP that isn\'t an address, rather than failing', function (string $method, array $body) {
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

it('sorts blocks by each sortable column', function (string $sort, array $expected) {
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
        ->json('items.*.id');

    expect($ids)->toBe(array_map(fn (string $key) => $blocks[$key]->id, $expected));
})->with([
    'name' => ['name', ['full', 'sparse', 'half', 'empty']],
    'name, descending' => ['-name', ['half', 'sparse', 'full', 'empty']],
    'block' => ['baseIp', ['half', 'empty', 'full', 'sparse']],
    'block, descending' => ['-baseIp', ['sparse', 'full', 'empty', 'half']],
    'units' => ['units', ['full', 'half', 'empty', 'sparse']],
    'units, descending' => ['-units', ['sparse', 'empty', 'half', 'full']],
    'in use' => ['inUse', ['empty', 'half', 'full', 'sparse']],
    'in use, descending' => ['-inUse', ['full', 'half', 'empty', 'sparse']],
]);
