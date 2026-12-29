<?php

use App\Models\Address;
use App\Models\NetworkInterface;
use App\Models\PortForward;
use App\Models\User;

beforeEach(function (): void {
    [$this->owner, $this->node, $this->server] = createServerModel();
    $this->node->forceFill(['fqdn' => 'pve-01.example.com'])->save();
    $this->address = fn () => $this->actingAs($this->owner)
        ->getJson('/api/client/v1/servers')
        ->assertOk()
        ->json('data.0.address');
    $this->all = fn () => $this->actingAs(User::factory()->create(['is_root_admin' => true]))
        ->getJson('/api/admin/servers')
        ->assertOk()
        ->json('data.0.addresses');
    $this->forward = fn (array $forward) => PortForward::create([
        'server_id' => $this->server->id,
        'protocol' => 'tcp',
        ...$forward,
    ]);
});

function putBehindNode($server, ?string $publicAddress = null): void
{
    $server->update(['network_interface_id' => NetworkInterface::create([
        'node_id' => $server->node_id,
        'name' => 'natnet',
        'sdn_zone' => 'natnet',
        'public_address' => $publicAddress,
        'port_forward_start' => 20000,
        'port_forward_end' => 20009,
    ])->id]);
}

it('lists the public IPv4 address first', function (): void {
    Address::factory()->ipv6()->create(['server_id' => $this->server->id, 'ip' => '2606:2800:220:1::1']);
    Address::factory()->create(['server_id' => $this->server->id, 'ip' => '10.0.0.5']);
    Address::factory()->create(['server_id' => $this->server->id, 'ip' => '93.184.216.34']);

    expect(($this->address)())->toBe('93.184.216.34');
});

it('prefers the primary among several', function (): void {
    Address::factory()->create(['server_id' => $this->server->id, 'ip' => '93.184.216.34']);
    $primary = Address::factory()->create(['server_id' => $this->server->id, 'ip' => '93.184.216.35']);
    $this->server->update(['primary_ipv4_address_id' => $primary->id]);

    expect(($this->address)())->toBe('93.184.216.35');
});

it('lists the forwarded address and port of a server behind its node', function (): void {
    putBehindNode($this->server);
    Address::factory()->create(['server_id' => $this->server->id, 'ip' => '10.98.0.5']);

    // Nothing leads to it yet.
    expect(($this->address)())->toBe('10.98.0.5');

    ($this->forward)(['public_port' => 20001, 'private_port' => 80]);
    ($this->forward)(['public_port' => 20002, 'private_port' => 22]);

    expect(($this->address)())->toBe('pve-01.example.com:20002');
});

it('leaves the address empty when there is none', function (): void {
    expect(($this->address)())->toBeNull();
});

it('has the address on the server itself, and the owner and every address for staff', function (): void {
    Address::factory()->create(['server_id' => $this->server->id, 'ip' => '10.0.0.5']);
    Address::factory()->create(['server_id' => $this->server->id, 'ip' => '93.184.216.34']);

    $this->actingAs($this->owner)
        ->getJson("/api/client/v1/servers/{$this->server->uuid}")
        ->assertOk()
        ->assertJsonPath('data.address', '93.184.216.34')
        ->assertJsonMissingPath('data.addresses')
        ->assertJsonMissingPath('data.owner');

    $this->actingAs(User::factory()->create(['is_root_admin' => true]))
        ->getJson("/api/admin/servers/{$this->server->id}")
        ->assertOk()
        ->assertJsonPath('data.address', '93.184.216.34')
        ->assertJsonCount(2, 'data.addresses')
        ->assertJsonPath('data.owner.name', $this->owner->name);
});

it('gives staff every address, the one from the customer\'s list first', function (): void {
    Address::factory()->create(['server_id' => $this->server->id, 'ip' => '10.0.0.5']);
    Address::factory()->ipv6()->create(['server_id' => $this->server->id, 'ip' => '2606:2800:220:1::1']);
    Address::factory()->create(['server_id' => $this->server->id, 'ip' => '93.184.216.34']);

    expect(collect(($this->all)())->pluck('kind', 'value')->all())->toBe([
        '93.184.216.34' => 'public',
        '2606:2800:220:1::1' => 'public',
        '10.0.0.5' => 'private',
    ]);

    $this->actingAs($this->owner)
        ->getJson('/api/client/v1/servers')
        ->assertOk()
        ->assertJsonMissingPath('data.0.addresses');
});

it('lists the port forwards that work, the one to sign in through first', function (): void {
    putBehindNode($this->server);
    Address::factory()->create(['server_id' => $this->server->id, 'ip' => '10.98.0.5']);
    ($this->forward)(['public_port' => 20001, 'private_port' => 27015, 'protocol' => 'udp']);
    ($this->forward)(['public_port' => 20002, 'private_port' => 3389]);
    ($this->forward)(['public_port' => 20003, 'private_port' => 22, 'refused_reason' => 'The port is taken.']);
    ($this->forward)(['public_port' => 20004, 'private_port' => 80]);

    expect(($this->all)())->toBe([
        ['kind' => 'forward', 'value' => 'pve-01.example.com:20002', 'port' => 3389, 'protocol' => 'tcp'],
        ['kind' => 'private', 'value' => '10.98.0.5', 'port' => null, 'protocol' => null],
        ['kind' => 'forward', 'value' => 'pve-01.example.com:20004', 'port' => 80, 'protocol' => 'tcp'],
        ['kind' => 'forward', 'value' => 'pve-01.example.com:20001', 'port' => 27015, 'protocol' => 'udp'],
    ]);
});

it('puts an IPv6 address in brackets before a port', function (): void {
    putBehindNode($this->server, '2606:2800:220:1::1');
    ($this->forward)(['public_port' => 20001, 'private_port' => 22]);

    expect(($this->address)())->toBe('[2606:2800:220:1::1]:20001');
});
