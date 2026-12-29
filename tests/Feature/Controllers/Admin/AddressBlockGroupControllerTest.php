<?php

use App\Enums\Admin\AdminPermission;
use App\Enums\Audit\AuditEvent;
use App\Models\AddressBlock;
use App\Models\AddressBlockGroup;
use App\Models\AddressBlockGroupToInterface;
use App\Models\AuditLog;
use App\Models\NetworkInterface;
use App\Models\Node;
use App\Models\Server;
use App\Models\User;

it('can filter address block groups by node', function (): void {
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
        ->assertJsonPath('data.0.id', $matchingGroup->id)
        ->assertJsonMissing(['id' => $otherGroup->id])
        ->assertJsonMissing(['id' => $unattachedGroup->id]);
});

it('records only the fields a pool update changed', function (): void {
    $group = AddressBlockGroup::factory()->create(['name' => 'Before', 'description' => null]);

    $this->travel(5)->seconds();

    $this->actingAs(admin())->putJson("/api/admin/address-block-groups/{$group->id}", [
        'name' => 'After',
        'description' => null,
    ])->assertOk();

    expect(AuditLog::query()->forEvent(AuditEvent::ADMIN_ADDRESS_BLOCK_GROUP_UPDATED)->sole()->properties['changed'])
        ->toBe(['name']);
});

it('detaches a pool from one bridge and leaves the node\'s other bridges on it', function (): void {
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

it('sets the nameservers a pool\'s servers get', function (): void {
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

it('lists the networks of a pool, and finds it by one or by an address in it', function (string $search, bool $found): void {
    $pool = AddressBlockGroup::factory()->create(['name' => 'public', 'description' => null]);
    foreach (['2001:db8::' => 64, '203.0.113.0' => 24] as $base => $prefix) {
        AddressBlock::factory()->for($pool)->create([
            'base_ip' => $base, 'gateway' => null, 'prefix_length_from' => $prefix, 'prefix_length_to' => str_contains($base, ':') ? 128 : 32,
        ]);
    }

    $response = $this->actingAs(admin())->getJson('/api/admin/address-block-groups?filter[*]='.urlencode($search))->assertOk();

    if ($found) {
        $response->assertJsonPath('data.0.ip_ranges', ['203.0.113.0/24', '2001:db8::/64']);
    } else {
        $response->assertJsonCount(0, 'data');
    }
})->with([
    ['203.0.113.0/24', true],
    ['203.0.113.77', true],
    ['203.0.', true],
    ['2001:DB8::5', true],
    ['198.51.100.7', false],
    ['203.0.113.*', false],
]);

describe('a new pool in one request', function (): void {
    beforeEach(function (): void {
        $this->actingAs(User::factory()->create(['is_root_admin' => true]));
        $this->bridge = NetworkInterface::create([
            'node_id' => Node::factory()->create()->id,
            'name' => 'vmbr0',
            'is_vlan_aware' => true,
        ]);
        $this->pool = fn (array $fields) => $this->postJson('/api/admin/address-block-groups', ['name' => 'Public', ...$fields]);
    });

    it('comes with its addresses and the bridge that uses them', function (): void {
        $id = ($this->pool)([
            // Not the network's first address: it is normalized.
            'cidr' => '203.0.113.7/24',
            'gateway' => '203.0.113.1',
            'network_interface_id' => $this->bridge->id,
            'vlan_tag' => 10,
        ])
            ->assertCreated()
            ->assertJsonPath('data.address_blocks_count', 1)
            ->assertJsonPath('data.nodes_count', 1)
            ->assertJsonPath('data.capacity.total_units', 256)
            ->json('data.id');

        $block = AddressBlock::query()->sole();

        expect($block->address_block_group_id)->toBe($id)
            ->and([$block->base_ip, $block->gateway, $block->prefix_length_from, $block->prefix_length_to])->toBe(['203.0.113.0', '203.0.113.1', 24, 32])
            ->and($block->addresses()->where('state', 'available')->count())->toBe(253)
            ->and($this->bridge->addressBlockGroups()->sole()->pivot->vlan_tag)->toBe(10);

        foreach ([AuditEvent::ADMIN_ADDRESS_BLOCK_GROUP_CREATED, AuditEvent::ADMIN_ADDRESS_BLOCK_CREATED, AuditEvent::ADMIN_ADDRESS_BLOCK_GROUP_NODE_ATTACHED] as $event) {
            expect(AuditLog::query()->forEvent($event)->count())->toBe(1);
        }
    });

    it('takes an IPv6 network and hands out what it is told to', function (array $fields, int $prefix): void {
        ($this->pool)(['cidr' => '2001:db8::/48', ...$fields])->assertCreated();

        expect(AddressBlock::query()->sole()->prefix_length_to)->toBe($prefix);
    })->with([
        'one address' => [[], 128],
        'a /64' => [['prefix_length_to' => 64, 'gateway' => '2001:db8::1'], 64],
    ]);

    it('can still be only a name', function (): void {
        ($this->pool)([])->assertCreated()->assertJsonPath('data.address_blocks_count', 0);

        // As the form sends it when nothing else was entered.
        ($this->pool)(['cidr' => '', 'gateway' => '', 'network_interface_id' => null, 'vlan_tag' => null])->assertCreated();
        expect(AddressBlock::query()->count())->toBe(0);
    });

    it('refuses what a block or an attachment can\'t be, and creates nothing', function (array $fields, string $field): void {
        ($this->pool)($fields)->assertStatus(422)->assertJsonValidationErrors($field);

        expect(AddressBlockGroup::query()->count())->toBe(0);
    })->with([
        'no prefix' => [['cidr' => '203.0.113.0'], 'cidr'],
        'not a network' => [['cidr' => 'public'], 'cidr'],
        'a prefix past the end' => [['cidr' => '203.0.113.0/33'], 'cidr'],
        'a gateway without a network' => [['gateway' => '203.0.113.1'], 'cidr'],
        'a gateway of the other version' => [['cidr' => '203.0.113.0/24', 'gateway' => '2001:db8::1'], 'gateway'],
        'more for each server than there is' => [['cidr' => '203.0.113.0/24', 'prefix_length_to' => 20], 'prefix_length_to'],
        'too long a prefix for IPv4' => [['cidr' => '203.0.113.0/24', 'prefix_length_to' => 64], 'prefix_length_to'],
        'a VLAN without a bridge' => [['cidr' => '203.0.113.0/24', 'vlan_tag' => 10], 'network_interface_id'],
        'a bridge that is gone' => [['cidr' => '203.0.113.0/24', 'network_interface_id' => 999_999], 'network_interface_id'],
    ]);

    it('refuses addresses another pool on the node has', function (): void {
        ($this->pool)(['cidr' => '203.0.113.0/24', 'network_interface_id' => $this->bridge->id])->assertCreated();

        ($this->pool)(['cidr' => '203.0.113.128/25', 'network_interface_id' => $this->bridge->id])
            ->assertStatus(422)
            ->assertJsonPath('errors.cidr.0', '203.0.113.128/25 overlaps 203.0.113.0/24 in the pool Public, which is on this node.');

        // A private range on another VLAN is a network of its own.
        ($this->pool)(['cidr' => '10.0.0.0/24', 'network_interface_id' => $this->bridge->id, 'vlan_tag' => 10])->assertCreated();
        ($this->pool)(['cidr' => '10.0.0.0/24', 'network_interface_id' => $this->bridge->id, 'vlan_tag' => 20])->assertCreated();
        ($this->pool)(['cidr' => '10.0.0.0/24', 'network_interface_id' => $this->bridge->id, 'vlan_tag' => 10])->assertStatus(422);
    });

    it('refuses a VLAN on a bridge without them, and a NAT network', function (): void {
        $this->bridge->update(['is_vlan_aware' => false]);
        ($this->pool)(['network_interface_id' => $this->bridge->id, 'vlan_tag' => 10])->assertStatus(422)->assertJsonValidationErrors('vlan_tag');

        $this->bridge->update(['sdn_zone' => 'natnet']);
        ($this->pool)(['network_interface_id' => $this->bridge->id])->assertStatus(422)->assertJsonValidationErrors('network_interface_id');
    });
});

it('gives a role that may not see servers only the names of those a pool can serve', function (): void {
    $owner = User::factory()->create(['email' => 'customer@example.com']);
    $node = Node::factory()->create();
    $pool = AddressBlockGroup::factory()->create();
    NetworkInterface::factory()->for($node)->create()->addressBlockGroups()->attach($pool);
    $server = Server::factory()->for($node)->for($owner)->create(['name' => 'web']);
    $url = "/api/admin/address-block-groups/{$pool->id}/compatible-servers";

    $this->actingAs(operator([AdminPermission::ADDRESS_BLOCK_GROUPS_MANAGE]))->getJson($url)
        ->assertOk()
        ->assertJsonPath('data', [['id' => $server->id, 'uuid' => $server->uuid, 'name' => 'web']])
        ->assertJsonPath('pagination.total', 1);
    // Finding it by its owner would say whose it is.
    $this->getJson("{$url}?filter[*]=customer@example.com")->assertOk()->assertJsonCount(0, 'data');
    $this->getJson("{$url}?filter[*]=web")->assertOk()->assertJsonCount(1, 'data');
    $this->getJson("{$url}?filter[user_id]={$owner->id}")->assertForbidden()->assertJsonPath('code', 'permission_missing');

    $this->actingAs(operator([AdminPermission::ADDRESS_BLOCK_GROUPS_MANAGE, AdminPermission::SERVERS_READ, AdminPermission::USERS_READ]))
        ->getJson("{$url}?filter[*]=customer@example.com")
        ->assertJsonPath('data.0.user_id', $owner->id);
});
