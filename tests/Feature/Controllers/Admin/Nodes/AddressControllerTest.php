<?php

use App\Models\AddressBlockGroup;
use App\Models\AddressBlockGroupToInterface;
use App\Models\NetworkInterface;
use App\Models\Node;
use App\Models\User;

beforeEach(function (): void {
    $this->user = User::factory()->create([
        'is_root_admin' => true,
    ]);
    $this->node = Node::factory()->create();
    $this->pool = AddressBlockGroup::factory()->create();
    $interface = NetworkInterface::create([
        'node_id' => $this->node->id,
        'name' => 'vmbr0',
    ]);
    AddressBlockGroupToInterface::create([
        'address_block_group_id' => $this->pool->id,
        'network_interface_id' => $interface->id,
    ]);
});

it('can fetch addresses', function (): void {
    $response = $this->actingAs($this->user)->getJson(
        "/api/admin/nodes/{$this->node->id}/addresses",
    );

    $response->assertOk();
});
