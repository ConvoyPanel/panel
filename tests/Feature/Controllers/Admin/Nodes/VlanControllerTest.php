<?php

use App\Models\NetworkInterface;
use App\Models\Node;
use App\Models\Server;
use App\Models\User;
use App\Models\Vlan;

beforeEach(function (): void {
    $this->user = User::factory()->create(['is_root_admin' => true]);
    $this->node = Node::factory()->create();
    $this->trunk = NetworkInterface::factory()->for($this->node)->trunk(100)->create();

    $this->url = "/api/admin/nodes/{$this->node->id}/network-interfaces/{$this->trunk->id}/vlans";
});

it('declares a vlan that no server uses yet', function (): void {
    $response = $this->actingAs($this->user)->postJson($this->url, [
        'tag' => 205,
        'name' => 'Customer A',
    ]);

    $response->assertCreated()
        ->assertJsonPath('data.tag', 205)
        ->assertJsonPath('data.name', 'Customer A')
        ->assertJsonPath('data.servers_count', 0);
});

it('adopts the servers already carrying a tag when it is declared', function (): void {
    Server::factory()->count(2)->for($this->node)->create([
        'network_interface_id' => $this->trunk->id,
        'vlan_tag' => 205,
    ]);

    $response = $this->actingAs($this->user)->postJson($this->url, [
        'tag' => 205,
        'name' => 'Customer A',
    ]);

    $response->assertCreated()->assertJsonPath('data.servers_count', 2);
});

it('rejects a duplicate tag on the same interface', function (): void {
    Vlan::factory()->for($this->trunk, 'networkInterface')->create(['tag' => 205]);

    $this->actingAs($this->user)
        ->postJson($this->url, ['tag' => 205])
        ->assertJsonValidationErrorFor('tag');
});

it('allows the same tag on a different interface', function (): void {
    Vlan::factory()->for($this->trunk, 'networkInterface')->create(['tag' => 205]);

    $other = NetworkInterface::factory()->for($this->node)->trunk()->create();

    $this->actingAs($this->user)
        ->postJson(
            "/api/admin/nodes/{$this->node->id}/network-interfaces/{$other->id}/vlans",
            ['tag' => 205],
        )
        ->assertCreated();
});

it('refuses to declare a vlan on a bridge that does not trunk', function (): void {
    $plain = NetworkInterface::factory()->for($this->node)->create();

    $this->actingAs($this->user)
        ->postJson(
            "/api/admin/nodes/{$this->node->id}/network-interfaces/{$plain->id}/vlans",
            ['tag' => 205],
        )
        ->assertJsonValidationErrorFor('tag');
});

it('cannot reach a vlan through another interface', function (): void {
    $vlan = Vlan::factory()->for($this->trunk, 'networkInterface')->create(['tag' => 205]);
    $other = NetworkInterface::factory()->for($this->node)->trunk()->create();

    $this->actingAs($this->user)
        ->deleteJson(
            "/api/admin/nodes/{$this->node->id}/network-interfaces/{$other->id}/vlans/{$vlan->id}",
        )
        ->assertNotFound();

    expect(Vlan::query()->whereKey($vlan->id)->exists())->toBeTrue();
});

it('leaves server tags alone when a declaration is deleted', function (): void {
    $vlan = Vlan::factory()->for($this->trunk, 'networkInterface')->create(['tag' => 205]);
    $server = Server::factory()->for($this->node)->create([
        'network_interface_id' => $this->trunk->id,
        'vlan_tag' => 205,
    ]);

    $this->actingAs($this->user)
        ->deleteJson("{$this->url}/{$vlan->id}")
        ->assertNoContent();

    // The tag is still what Proxmox is told; the VLAN simply goes back to
    // being undeclared.
    expect($server->refresh()->vlan_tag)->toBe(205);
});

it('refuses a tag the bridge does not allow in Proxmox', function (): void {
    fakeNodeBridges([
        ['iface' => $this->trunk->name, 'bridge_vlan_aware' => 1, 'bridge_vids' => '100-200'],
    ]);

    $this->actingAs($this->user)
        ->postJson($this->url, ['tag' => 205])
        ->assertJsonValidationErrors([
            'tag' => "{$this->trunk->name} only allows VLAN tags 100–200 in Proxmox.",
        ]);

    $this->actingAs($this->user)
        ->postJson($this->url, ['tag' => 150])
        ->assertCreated()
        ->assertJsonPath('data.is_allowed', true);
});

it('reads the bridge from Proxmox before declaring a vlan on it', function (): void {
    fakeNodeBridges([['iface' => $this->trunk->name]]);

    $this->actingAs($this->user)
        ->postJson($this->url, ['tag' => 205])
        ->assertJsonValidationErrors([
            'tag' => "{$this->trunk->name} isn’t VLAN-aware in Proxmox. Turn on VLAN aware for it in Proxmox, then declare VLANs on it.",
        ]);

    expect($this->trunk->refresh()->is_vlan_aware)->toBeFalse();
});

it('still renames a vlan that Proxmox stopped allowing', function (): void {
    $vlan = Vlan::factory()->for($this->trunk, 'networkInterface')->create(['tag' => 205]);
    fakeNodeBridges([
        ['iface' => $this->trunk->name, 'bridge_vlan_aware' => 1, 'bridge_vids' => '100-200'],
    ]);

    $this->actingAs($this->user)
        ->putJson("{$this->url}/{$vlan->id}", ['tag' => 205, 'name' => 'Old customers'])
        ->assertOk()
        ->assertJsonPath('data.name', 'Old customers')
        ->assertJsonPath('data.is_allowed', false);
});
