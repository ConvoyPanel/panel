<?php

use App\Models\AddressBlock;
use App\Models\AddressBlockGroup;
use App\Models\NetworkInterface;
use App\Models\Node;
use App\Models\User;
use App\Support\Anchor\AnchorProtocol;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;

beforeEach(function () {
    Sleep::fake();

    $this->user = User::factory()->create(['is_root_admin' => true]);
    $this->node = Node::factory()->create(['name' => 'pve-01']);
});

afterEach(fn () => Sleep::fake(false));

/**
 * A node with one uplink bridge and an SDN config that starts empty and
 * remembers what was created or deleted. Every request is recorded as
 * `METHOD path` so tests can check the order Proxmox saw them in.
 *
 * @param  array<string, mixed>  $overrides  `METHOD path` => response, checked first
 */
function fakeSdn(array $overrides = [], string $exitStatus = 'OK'): object
{
    $state = new class
    {
        public array $zones = [];

        public array $vnets = [];

        public array $subnets = [];

        public array $calls = [];
    };

    Http::fake(function (Request $request) use ($state, $overrides, $exitStatus) {
        // The Proxmox path, as it goes through the node's agent.
        $path = Str::after(parse_url($request->url(), PHP_URL_PATH), AnchorProtocol::PVE_PROXY_PATH);
        $call = $request->method().' '.$path;
        $state->calls[] = $call;

        if (array_key_exists($call, $overrides)) {
            return $overrides[$call];
        }

        return match (true) {
            $call === 'GET /api2/json/nodes/pve-01/network' => Http::response(['data' => [
                ['iface' => 'vmbr0', 'type' => 'bridge', 'active' => 1, 'cidr' => '203.0.113.10/24'],
                ['iface' => 'vmbr1', 'type' => 'bridge', 'active' => 1, 'cidr' => '10.99.0.1/24'],
            ]]),
            $call === 'GET /api2/json/cluster/sdn/zones' => Http::response(['data' => array_map(fn ($zone) => ['zone' => $zone, 'type' => 'simple'], $state->zones)]),
            $call === 'GET /api2/json/cluster/sdn/vnets' => Http::response(['data' => array_map(fn ($vnet) => ['vnet' => $vnet], $state->vnets)]),
            $call === 'POST /api2/json/cluster/sdn/zones' => (function () use ($state, $request) {
                $state->zones[] = $request['zone'];

                return Http::response(['data' => null]);
            })(),
            $call === 'POST /api2/json/cluster/sdn/vnets' => (function () use ($state, $request) {
                $state->vnets[] = $request['vnet'];

                return Http::response(['data' => null]);
            })(),
            str_ends_with($call, '/subnets') && $request->method() === 'POST' => (function () use ($state, $request) {
                $state->subnets[] = 'natnet-'.str_replace('/', '-', $request['subnet']);

                return Http::response(['data' => null]);
            })(),
            str_ends_with($call, '/subnets') => Http::response(['data' => array_map(fn ($id) => ['subnet' => $id], $state->subnets)]),
            str_starts_with($call, 'DELETE /api2/json/cluster/sdn/vnets/natnet/subnets/') => (function () use ($state) {
                array_pop($state->subnets);

                return Http::response(['data' => null]);
            })(),
            $call === 'DELETE /api2/json/cluster/sdn/vnets/natnet' => (function () use ($state) {
                $state->vnets = [];

                return Http::response(['data' => null]);
            })(),
            $call === 'DELETE /api2/json/cluster/sdn/zones/natnet' => (function () use ($state) {
                $state->zones = [];

                return Http::response(['data' => null]);
            })(),
            $call === 'PUT /api2/json/cluster/sdn' => Http::response(['data' => 'UPID:pve-01:00001:00000001:00000001:reloadnetworkall::root@pam:']),
            str_contains($call, '/tasks/') => Http::response(['data' => [
                'upid' => 'UPID:pve-01:00001:00000001:00000001:reloadnetworkall::root@pam:',
                'node' => 'pve-01',
                'pid' => 1,
                'pstart' => 1,
                'starttime' => 1700000000,
                'type' => 'reloadnetworkall',
                'id' => '',
                'user' => 'root@pam',
                'status' => 'stopped',
                'exitstatus' => $exitStatus,
            ]]),
            default => Http::response(['errors' => ['path' => "unexpected {$call}"]], 500),
        };
    });

    return $state;
}

it('creates an SDN NAT network with a pool for it', function () {
    $sdn = fakeSdn();

    $response = $this->actingAs($this->user)->postJson(
        "/api/admin/nodes/{$this->node->id}/network-interfaces/nat",
        [
            'name' => 'natnet',
            // Not the network address: it is normalised.
            'cidr' => '10.98.0.5/24',
            'description' => 'Customer NAT',
            'port_forward_start' => 20000,
            'port_forward_end' => 20999,
            'port_forward_limit' => 5,
        ],
    );

    $response->assertCreated()
        ->assertJsonPath('data.name', 'natnet')
        ->assertJsonPath('data.isManagedNat', true)
        ->assertJsonPath('data.portForwardStart', 20000)
        ->assertJsonPath('data.portForwardEnd', 20999)
        ->assertJsonPath('data.portForwardLimit', 5)
        ->assertJsonPath('data.addressPoolsCount', 1);

    Http::assertSent(fn (Request $request) => $request->method() === 'POST'
        && str_ends_with($request->url(), '/cluster/sdn/zones')
        && $request['type'] === 'simple'
        && $request['zone'] === 'natnet'
        && $request['nodes'] === 'pve-01');
    Http::assertSent(fn (Request $request) => $request->method() === 'POST'
        && str_ends_with($request->url(), '/cluster/sdn/vnets/natnet/subnets')
        && $request['subnet'] === '10.98.0.0/24'
        && $request['gateway'] === '10.98.0.1'
        && $request['snat'] === true);
    expect($sdn->calls)->toContain('PUT /api2/json/cluster/sdn');

    $interface = NetworkInterface::query()->where('name', 'natnet')->sole();
    expect($interface->sdn_zone)->toBe('natnet')
        ->and($interface->description)->toBe('Customer NAT');

    $pool = $interface->addressBlockGroups()->sole();
    $block = $pool->addressBlocks()->sole();
    expect($block->base_ip)->toBe('10.98.0.0')
        ->and($block->prefix_length_from)->toBe(24)
        ->and($block->prefix_length_to)->toBe(32)
        ->and($block->gateway)->toBe('10.98.0.1');
});

it('refuses a public or oversized network', function (string $cidr) {
    fakeSdn();

    $this->actingAs($this->user)
        ->postJson("/api/admin/nodes/{$this->node->id}/network-interfaces/nat", ['name' => 'natnet', 'cidr' => $cidr])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('cidr');

    Http::assertNothingSent();
})->with(['203.0.113.0/24', '10.0.0.0/8', '10.0.0.0/30', 'fd00::/64', '10.98.0.1', 'nonsense']);

it('refuses a name Proxmox would reject', function (string $name) {
    fakeSdn();

    $this->actingAs($this->user)
        ->postJson("/api/admin/nodes/{$this->node->id}/network-interfaces/nat", ['name' => $name, 'cidr' => '10.98.0.0/24'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('name');
})->with(['a', 'toolongname', '1net', 'nat-net', 'NatNet']);

it('refuses a network that overlaps a bridge on the node', function () {
    fakeSdn();

    $this->actingAs($this->user)
        ->postJson("/api/admin/nodes/{$this->node->id}/network-interfaces/nat", ['name' => 'natnet', 'cidr' => '10.99.0.0/16'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['cidr' => 'vmbr1']);

    expect(NetworkInterface::query()->count())->toBe(0);
});

it('refuses a name the node or the cluster already uses', function () {
    $sdn = fakeSdn();
    $sdn->vnets = ['natnet'];

    $this->actingAs($this->user)
        ->postJson("/api/admin/nodes/{$this->node->id}/network-interfaces/nat", ['name' => 'natnet', 'cidr' => '10.98.0.0/24'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['name' => 'SDN']);

    $this->actingAs($this->user)
        ->postJson("/api/admin/nodes/{$this->node->id}/network-interfaces/nat", ['name' => 'vmbr0', 'cidr' => '10.98.0.0/24'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['name' => 'bridge']);
});

it('refuses a forwarding range over ports the node uses', function () {
    fakeSdn();

    $this->actingAs($this->user)
        ->postJson("/api/admin/nodes/{$this->node->id}/network-interfaces/nat", [
            'name' => 'natnet',
            'cidr' => '10.98.0.0/24',
            'port_forward_start' => 8000,
            'port_forward_end' => 8100,
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['port_forward_start' => '8006']);
});

it('removes what it created when Proxmox fails part way', function () {
    $sdn = fakeSdn([
        'POST /api2/json/cluster/sdn/vnets/natnet/subnets' => Http::response(['errors' => ['gateway' => 'invalid gateway']], 400),
    ]);

    $this->actingAs($this->user)
        ->postJson("/api/admin/nodes/{$this->node->id}/network-interfaces/nat", ['name' => 'natnet', 'cidr' => '10.98.0.0/24'])
        ->assertStatus(502)
        ->assertJsonPath('code', 'sdn_change_failed')
        ->assertJsonPath('message', fn (string $message) => str_contains($message, 'invalid gateway'));

    expect($sdn->zones)->toBe([])
        ->and($sdn->vnets)->toBe([])
        ->and(NetworkInterface::query()->count())->toBe(0)
        ->and(AddressBlockGroup::query()->count())->toBe(0);
});

it('keeps nothing when applying the change fails', function () {
    fakeSdn(exitStatus: 'command \'ifreload -a\' failed: exit code 1');

    $this->actingAs($this->user)
        ->postJson("/api/admin/nodes/{$this->node->id}/network-interfaces/nat", ['name' => 'natnet', 'cidr' => '10.98.0.0/24'])
        ->assertStatus(502);

    expect(NetworkInterface::query()->count())->toBe(0);
});

it('removes the SDN objects and the pool when a NAT network is deleted', function () {
    $sdn = fakeSdn();

    $this->actingAs($this->user)
        ->postJson("/api/admin/nodes/{$this->node->id}/network-interfaces/nat", ['name' => 'natnet', 'cidr' => '10.98.0.0/24'])
        ->assertCreated();

    $interface = NetworkInterface::query()->where('name', 'natnet')->sole();

    $this->actingAs($this->user)
        ->deleteJson("/api/admin/nodes/{$this->node->id}/network-interfaces/{$interface->id}")
        ->assertNoContent();

    expect($sdn->subnets)->toBe([])
        ->and($sdn->vnets)->toBe([])
        ->and($sdn->zones)->toBe([])
        ->and(NetworkInterface::query()->count())->toBe(0)
        ->and(AddressBlockGroup::query()->count())->toBe(0)
        ->and(AddressBlock::query()->count())->toBe(0);
});

it('keeps the interface when Proxmox refuses to delete the NAT network', function () {
    fakeSdn([
        'DELETE /api2/json/cluster/sdn/zones/natnet' => Http::response(['message' => 'zone is in use'], 500),
    ]);

    $this->actingAs($this->user)
        ->postJson("/api/admin/nodes/{$this->node->id}/network-interfaces/nat", ['name' => 'natnet', 'cidr' => '10.98.0.0/24'])
        ->assertCreated();

    $interface = NetworkInterface::query()->where('name', 'natnet')->sole();

    $this->actingAs($this->user)
        ->deleteJson("/api/admin/nodes/{$this->node->id}/network-interfaces/{$interface->id}")
        ->assertStatus(502);

    expect($interface->fresh())->not->toBeNull();
});

it('does not let a NAT network be renamed', function () {
    $interface = NetworkInterface::create([
        'node_id' => $this->node->id,
        'name' => 'natnet',
        'sdn_zone' => 'natnet',
    ]);

    $this->actingAs($this->user)
        ->putJson("/api/admin/nodes/{$this->node->id}/network-interfaces/{$interface->id}", ['name' => 'other'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('name');
});
