<?php

use App\Models\AddressBlockGroup;
use App\Models\NetworkInterface;
use App\Models\Node;
use App\Models\User;

/*
 * Postgres's LIKE is case-sensitive, where MySQL's was not, so each admin search box matches
 * with ILIKE. Each search here is typed in a different case from what it finds.
 */

it('searches nodes in any case', function (): void {
    $node = Node::factory()->create(['display_name' => 'Frankfurt One', 'fqdn' => 'fra1.example.com']);

    foreach (['frankfurt', 'FRA1.EXAMPLE'] as $search) {
        $this->actingAs(admin())
            ->getJson('/api/admin/nodes?filter[*]='.urlencode($search))
            ->assertOk()
            ->assertJsonPath('data.0.id', $node->id);
    }
});

it('searches address block groups in any case', function (): void {
    $group = AddressBlockGroup::factory()->create(['name' => 'Public Pool', 'description' => 'Customer Addresses']);

    foreach (['public', 'CUSTOMER'] as $search) {
        $this->actingAs(admin())
            ->getJson('/api/admin/address-block-groups?filter[*]='.urlencode($search))
            ->assertOk()
            ->assertJsonPath('data.0.id', $group->id);
    }
});

it('searches users in any case', function (): void {
    $user = User::factory()->create(['name' => 'Wren Alcott', 'email' => 'wren@example.com']);

    foreach (['ALCOTT', 'WREN@EXAMPLE'] as $search) {
        $this->actingAs(admin())
            ->getJson('/api/admin/users?filter[*]='.urlencode($search))
            ->assertOk()
            ->assertJsonPath('data.0.id', $user->id);
    }
});

it('searches servers in any case', function (): void {
    [, , $server] = createServerModel();
    $server->update(['name' => 'Billing Box', 'hostname' => 'billing.example.com']);

    foreach (['BILLING BOX', 'Billing.Example', strtoupper($server->uuid_short)] as $search) {
        $this->actingAs(admin())
            ->getJson('/api/admin/servers?filter[*]='.urlencode($search))
            ->assertOk()
            ->assertJsonPath('data.0.id', $server->id);
    }
});

it('searches a group\'s attached nodes in any case, and only that group\'s', function (): void {
    $node = Node::factory()->create(['display_name' => 'Frankfurt One']);
    $group = AddressBlockGroup::factory()->create();
    $interface = NetworkInterface::factory()->for($node)->create(['name' => 'vmbr0']);
    $group->networkInterfaces()->attach($interface);

    // Attached to another group, on a node that matches the search.
    $otherInterface = NetworkInterface::factory()->for($node)->create(['name' => 'vmbr1']);
    AddressBlockGroup::factory()->create()->networkInterfaces()->attach($otherInterface);

    $this->actingAs(admin())
        ->getJson("/api/admin/address-block-groups/{$group->id}/nodes?filter[*]=FRANKFURT")
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $interface->id);
});
