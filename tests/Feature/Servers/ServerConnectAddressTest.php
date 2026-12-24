<?php

use App\Models\Address;
use App\Models\NetworkInterface;
use App\Models\PortForward;

beforeEach(function () {
    [$this->owner, $this->node, $this->server] = createServerModel();
    $this->node->forceFill(['fqdn' => 'pve-01.example.com'])->save();
    $this->address = fn () => $this->actingAs($this->owner)
        ->getJson('/api/client/servers')
        ->assertOk()
        ->json('items.0.address');
});

it('lists the public IPv4 address first', function () {
    Address::factory()->ipv6()->create(['server_id' => $this->server->id, 'ip' => '2606:2800:220:1::1']);
    Address::factory()->create(['server_id' => $this->server->id, 'ip' => '10.0.0.5']);
    Address::factory()->create(['server_id' => $this->server->id, 'ip' => '93.184.216.34']);

    expect(($this->address)())->toBe('93.184.216.34');
});

it('prefers the primary among several', function () {
    Address::factory()->create(['server_id' => $this->server->id, 'ip' => '93.184.216.34']);
    $primary = Address::factory()->create(['server_id' => $this->server->id, 'ip' => '93.184.216.35']);
    $this->server->update(['primary_ipv4_address_id' => $primary->id]);

    expect(($this->address)())->toBe('93.184.216.35');
});

it('lists the forwarded address and port of a server behind its node', function () {
    $interface = NetworkInterface::create([
        'node_id' => $this->node->id,
        'name' => 'natnet',
        'sdn_zone' => 'natnet',
        'port_forward_start' => 20000,
        'port_forward_end' => 20009,
    ]);
    $this->server->update(['network_interface_id' => $interface->id]);
    Address::factory()->create(['server_id' => $this->server->id, 'ip' => '10.98.0.5']);

    // Nothing leads to it yet.
    expect(($this->address)())->toBe('10.98.0.5');

    foreach ([[20001, 80], [20002, 22]] as [$public, $private]) {
        PortForward::create([
            'server_id' => $this->server->id,
            'protocol' => 'tcp',
            'public_port' => $public,
            'private_port' => $private,
        ]);
    }

    expect(($this->address)())->toBe('pve-01.example.com:20002');
});

it('leaves the address empty when there is none, and out of a single server', function () {
    expect(($this->address)())->toBeNull();

    $this->actingAs($this->owner)
        ->getJson("/api/client/servers/{$this->server->uuid}")
        ->assertOk()
        ->assertJsonMissingPath('data.address');
});
