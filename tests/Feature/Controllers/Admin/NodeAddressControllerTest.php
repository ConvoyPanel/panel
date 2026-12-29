<?php

use App\Models\Address;
use App\Models\AddressBlock;
use App\Models\AddressBlockGroup;
use App\Models\NetworkInterface;
use App\Models\Node;

/** A node with one block on one of its bridges, holding 192.0.2.10 and 192.0.2.20. */
function nodeWithAddresses(): array
{
    $node = Node::factory()->create();
    $interface = NetworkInterface::factory()->for($node)->create();
    $group = AddressBlockGroup::factory()->create();
    $group->networkInterfaces()->attach($interface);
    $block = AddressBlock::factory()->create([
        'address_block_group_id' => $group->id,
        'base_ip' => '192.0.2.0',
        'gateway' => '192.0.2.1',
        'prefix_length_from' => 24,
        'prefix_length_to' => 32,
        'mac_address' => 'BC:24:11:87:BF:59',
    ]);
    $first = Address::factory()->create(['address_block_id' => $block->id, 'ip' => '192.0.2.10']);
    Address::factory()->create(['address_block_id' => $block->id, 'ip' => '192.0.2.20']);

    return [$node, $first];
}

it('searches a node\'s addresses by part of the IP', function (): void {
    [$node] = nodeWithAddresses();

    $this->actingAs(admin())
        ->getJson("/api/admin/nodes/{$node->id}/addresses?filter[*]=2.10")
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.ip', '192.0.2.10');
});

it('searches a node\'s addresses by their block\'s MAC in any form', function (): void {
    [$node] = nodeWithAddresses();

    $this->actingAs(admin())
        ->getJson("/api/admin/nodes/{$node->id}/addresses?filter[*]=bc-24-11-87-bf-59")
        ->assertOk()
        ->assertJsonCount(2, 'data');
});

it('searches a node\'s addresses by ID', function (): void {
    [$node, $first] = nodeWithAddresses();

    // Its digits can also be part of the other address's MAC.
    $ids = $this->actingAs(admin())
        ->getJson("/api/admin/nodes/{$node->id}/addresses?filter[*]={$first->id}")
        ->assertOk()
        ->json('data.*.id');

    expect($ids)->toContain($first->id);
});

it('finds nothing, rather than failing, for text that is none of those', function (): void {
    [$node] = nodeWithAddresses();

    $this->actingAs(admin())
        ->getJson("/api/admin/nodes/{$node->id}/addresses?filter[*]=web")
        ->assertOk()
        ->assertJsonCount(0, 'data');
});

it('filters a node\'s addresses by server, or to the unassigned ones', function (): void {
    [$node, $first] = nodeWithAddresses();
    [, , $server] = createServerModel();
    $first->update(['server_id' => $server->id]);

    $this->actingAs(admin())
        ->getJson("/api/admin/nodes/{$node->id}/addresses?filter[server_id]={$server->id}")
        ->assertOk()
        ->assertJsonCount(1, 'data');

    $this->actingAs(admin())
        ->getJson("/api/admin/nodes/{$node->id}/addresses?filter[server_id]=")
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.ip', '192.0.2.20');

    // Postgres refused this as a bigint.
    $this->actingAs(admin())
        ->getJson("/api/admin/nodes/{$node->id}/addresses?filter[server_id]=abc")
        ->assertJsonValidationErrorFor('filter.server_id');
});
