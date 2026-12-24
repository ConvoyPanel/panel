<?php

use App\Enums\Audit\AuditEvent;
use App\Models\AddressBlock;
use App\Models\AddressBlockGroup;
use App\Models\AddressBlockGroupToInterface;
use App\Models\AuditLog;
use App\Models\NetworkInterface;
use App\Models\Node;
use App\Models\User;

it('can filter address block groups by node', function () {
    $admin = User::factory()->create(['is_root_admin' => true]);
    $node = Node::factory()->create();
    $otherNode = Node::factory()->create();

    $matchingGroup = AddressBlockGroup::factory()->create(['name' => 'matching']);
    $otherGroup = AddressBlockGroup::factory()->create(['name' => 'other']);
    $unattachedGroup = AddressBlockGroup::factory()->create(['name' => 'unattached']);

    $interface = NetworkInterface::create([
        'node_id' => $node->id,
        'name' => 'vmbr0',
    ]);
    $otherInterface = NetworkInterface::create([
        'node_id' => $otherNode->id,
        'name' => 'vmbr1',
    ]);

    AddressBlockGroupToInterface::create([
        'address_block_group_id' => $matchingGroup->id,
        'network_interface_id' => $interface->id,
    ]);
    AddressBlockGroupToInterface::create([
        'address_block_group_id' => $otherGroup->id,
        'network_interface_id' => $otherInterface->id,
    ]);

    $response = $this->actingAs($admin)->getJson(
        "/api/admin/address-block-groups?filter[node_id]={$node->id}",
    );

    $response
        ->assertOk()
        ->assertJsonPath('pagination.total', 1)
        ->assertJsonPath('items.0.id', $matchingGroup->id)
        ->assertJsonMissing(['id' => $otherGroup->id])
        ->assertJsonMissing(['id' => $unattachedGroup->id]);
});

it('records only the fields a pool update changed', function () {
    $group = AddressBlockGroup::factory()->create(['name' => 'Before', 'description' => null]);

    $this->travel(5)->seconds();

    $this->actingAs(admin())->putJson("/api/admin/address-block-groups/{$group->id}", [
        'name' => 'After',
        'description' => null,
    ])->assertOk();

    expect(AuditLog::query()->forEvent(AuditEvent::ADMIN_ADDRESS_BLOCK_GROUP_UPDATED)->sole()->properties['changed'])
        ->toBe(['name']);
});

it('detaches a pool from one bridge and leaves the node\'s other bridges on it', function () {
    $admin = User::factory()->create(['is_root_admin' => true]);
    $node = Node::factory()->create();
    $pool = AddressBlockGroup::factory()->create();
    $vmbr0 = NetworkInterface::create(['node_id' => $node->id, 'name' => 'vmbr0']);
    $vmbr1 = NetworkInterface::create(['node_id' => $node->id, 'name' => 'vmbr1']);
    $elsewhere = NetworkInterface::create(['node_id' => Node::factory()->create()->id, 'name' => 'vmbr0']);
    $pool->networkInterfaces()->attach([$vmbr0->id, $vmbr1->id, $elsewhere->id]);

    // A bridge on another node isn't this node's to detach.
    $this->actingAs($admin)
        ->deleteJson("/api/admin/address-block-groups/{$pool->id}/nodes/{$node->id}?network_interface_id={$elsewhere->id}")
        ->assertJsonValidationErrorFor('network_interface_id');

    $this->actingAs($admin)
        ->deleteJson("/api/admin/address-block-groups/{$pool->id}/nodes/{$node->id}?network_interface_id={$vmbr0->id}")
        ->assertNoContent();

    expect($pool->networkInterfaces()->pluck('network_interfaces.id')->sort()->values()->all())
        ->toBe(collect([$vmbr1->id, $elsewhere->id])->sort()->values()->all())
        ->and(AuditLog::query()->forEvent(AuditEvent::ADMIN_ADDRESS_BLOCK_GROUP_NODE_DETACHED)->sole()->properties['interface'])
        ->toBe('vmbr0');

    // Without a bridge, every bridge on the node goes, as before.
    $this->actingAs($admin)
        ->deleteJson("/api/admin/address-block-groups/{$pool->id}/nodes/{$node->id}")
        ->assertNoContent();

    expect($pool->networkInterfaces()->pluck('network_interfaces.id')->all())->toBe([$elsewhere->id]);
});

it('sets the nameservers a pool\'s servers get', function () {
    $group = AddressBlockGroup::factory()->create();

    $this->actingAs(admin())->putJson("/api/admin/address-block-groups/{$group->id}", [
        'name' => $group->name,
        'nameservers' => ['1.1.1.1', '1.0.0.1'],
    ])->assertOk()->assertJsonPath('data.nameservers', ['1.1.1.1', '1.0.0.1']);

    $this->actingAs(admin())->putJson("/api/admin/address-block-groups/{$group->id}", [
        'name' => $group->name,
        'nameservers' => ['1.1.1.1', '1.0.0.1', '8.8.8.8', '8.8.4.4'],
    ])->assertJsonValidationErrorFor('nameservers');
});

it('lists the networks of a pool, and finds it by one or by an address in it', function (string $search, bool $found) {
    $pool = AddressBlockGroup::factory()->create(['name' => 'public', 'description' => null]);
    foreach (['2001:db8::' => 64, '203.0.113.0' => 24] as $base => $prefix) {
        AddressBlock::factory()->for($pool)->create([
            'base_ip' => $base, 'gateway' => null, 'prefix_length_from' => $prefix, 'prefix_length_to' => str_contains($base, ':') ? 128 : 32,
        ]);
    }

    $response = $this->actingAs(admin())->getJson('/api/admin/address-block-groups?filter[*]='.urlencode($search))->assertOk();

    if ($found) {
        $response->assertJsonPath('items.0.ipRanges', ['203.0.113.0/24', '2001:db8::/64']);
    } else {
        $response->assertJsonCount(0, 'items');
    }
})->with([
    ['203.0.113.0/24', true],
    ['203.0.113.77', true],
    ['203.0.', true],
    ['2001:DB8::5', true],
    ['198.51.100.7', false],
    ['203.0.113.*', false],
]);
