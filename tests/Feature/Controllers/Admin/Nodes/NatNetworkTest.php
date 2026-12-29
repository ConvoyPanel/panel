<?php

use App\Enums\Audit\AuditEvent;
use App\Enums\Network\AddressState;
use App\Jobs\Node\ReconcileNodeAccessJob;
use App\Models\AddressBlock;
use App\Models\AddressBlockGroup;
use App\Models\AuditLog;
use App\Models\NetworkInterface;
use App\Models\Node;
use App\Models\User;
use App\Support\Anchor\AnchorProtocol;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;

beforeEach(function (): void {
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

        /** @var array<string, bool> Vnet name => whether its guests are kept apart. */
        public array $isolated = [];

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
                $state->isolated[$request['vnet']] = (bool) ($request['isolate-ports'] ?? false);

                return Http::response(['data' => null]);
            })(),
            str_starts_with($call, 'PUT /api2/json/cluster/sdn/vnets/') => (function () use ($state, $request, $path) {
                $state->isolated[Str::afterLast($path, '/')] = (bool) $request['isolate-ports'];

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

it('creates an SDN NAT network with a pool for it', function (): void {
    $sdn = fakeSdn();

    $response = $this->actingAs($this->user)->postJson(
        "/api/admin/nodes/{$this->node->id}/network-interfaces/nat",
        [
            'name' => 'natnet',
            // Not the network address: it is normalized.
            'cidr' => '10.98.0.5/24',
            'description' => 'Customer NAT',
            'port_forward_start' => 20000,
            'port_forward_end' => 20999,
            'port_forward_limit' => 5,
        ],
    );

    $response->assertCreated()
        ->assertJsonPath('data.name', 'natnet')
        ->assertJsonPath('data.is_managed_nat', true)
        ->assertJsonPath('data.port_forward_start', 20000)
        ->assertJsonPath('data.port_forward_end', 20999)
        ->assertJsonPath('data.port_forward_limit', 5)
        ->assertJsonPath('data.address_pools_count', 1);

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
    expect($pool->nat_network_id)->toBe($interface->id);
    $block = $pool->addressBlocks()->sole();
    expect($block->base_ip)->toBe('10.98.0.0')
        ->and($block->prefix_length_from)->toBe(24)
        ->and($block->prefix_length_to)->toBe(32)
        ->and($block->gateway)->toBe('10.98.0.1');

    // Its addresses exist, so a server can take one: the network address,
    // gateway and broadcast held back, the rest free.
    expect($block->addresses()->count())->toBe(256)
        ->and($block->addresses()->where('state', AddressState::Available)->count())->toBe(253)
        ->and($block->addresses()->where('state', AddressState::Reserved)->orderBy('ip')->pluck('ip')->all())
        ->toBe(['10.98.0.0', '10.98.0.1', '10.98.0.255']);

    // On the network's own prefix: a /32 with the gateway off-subnet is what
    // Windows refuses, leaving the guest on DHCP.
    expect($block->addresses()->distinct()->pluck('prefix_length')->map(fn ($p) => (int) $p)->all())->toBe([24]);
});

it('creates every address of a large NAT network', function (): void {
    fakeSdn();

    $this->actingAs($this->user)
        ->postJson("/api/admin/nodes/{$this->node->id}/network-interfaces/nat", ['name' => 'natnet', 'cidr' => '10.98.0.0/20'])
        ->assertCreated();

    expect(AddressBlock::query()->sole()->addresses()->count())->toBe(4096);
});

it('refuses a public or oversized network', function (string $cidr): void {
    fakeSdn();

    $this->actingAs($this->user)
        ->postJson("/api/admin/nodes/{$this->node->id}/network-interfaces/nat", ['name' => 'natnet', 'cidr' => $cidr])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('cidr');

    Http::assertNothingSent();
})->with(['203.0.113.0/24', '10.0.0.0/8', '10.0.0.0/30', 'fd00::/64', '10.98.0.1', 'nonsense']);

it('refuses a name Proxmox would reject', function (string $name): void {
    fakeSdn();

    $this->actingAs($this->user)
        ->postJson("/api/admin/nodes/{$this->node->id}/network-interfaces/nat", ['name' => $name, 'cidr' => '10.98.0.0/24'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('name');
})->with(['a', 'toolongname', '1net', 'nat-net', 'NatNet']);

it('refuses a network that overlaps a bridge on the node', function (): void {
    fakeSdn();

    $this->actingAs($this->user)
        ->postJson("/api/admin/nodes/{$this->node->id}/network-interfaces/nat", ['name' => 'natnet', 'cidr' => '10.99.0.0/16'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['cidr' => 'vmbr1']);

    expect(NetworkInterface::query()->count())->toBe(0);
});

it('refuses a name the node or the cluster already uses', function (): void {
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

it('refuses a forwarding range over ports the node uses', function (): void {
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

it('removes what it created when Proxmox fails part way', function (): void {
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

it('keeps nothing when applying the change fails', function (): void {
    fakeSdn(exitStatus: 'command \'ifreload -a\' failed: exit code 1');

    $this->actingAs($this->user)
        ->postJson("/api/admin/nodes/{$this->node->id}/network-interfaces/nat", ['name' => 'natnet', 'cidr' => '10.98.0.0/24'])
        ->assertStatus(502);

    expect(NetworkInterface::query()->count())->toBe(0);
});

it('removes the SDN objects and the pool when a NAT network is deleted', function (): void {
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

it('keeps the interface when Proxmox refuses to delete the NAT network', function (): void {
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

it('does not let a NAT network be renamed', function (): void {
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

/**
 * A NAT network, its pool and the pool's block, as creating one leaves them.
 *
 * @return array{NetworkInterface, AddressBlockGroup, AddressBlock}
 */
function natNetworkWithPool(Node $node): array
{
    $interface = NetworkInterface::create(['node_id' => $node->id, 'name' => 'natnet', 'sdn_zone' => 'natnet']);
    $pool = AddressBlockGroup::create(['name' => 'natnet on pve-01', 'nat_network_id' => $interface->id]);
    $block = $pool->addressBlocks()->create([
        'base_ip' => '10.98.0.0',
        'prefix_length_from' => 24,
        'prefix_length_to' => 32,
        'gateway' => '10.98.0.1',
    ]);
    $pool->networkInterfaces()->attach($interface->id);

    return [$interface, $pool, $block];
}

it('says which NAT network a pool belongs to', function (): void {
    [$interface, $pool] = natNetworkWithPool($this->node);
    $other = AddressBlockGroup::factory()->create();

    $this->actingAs($this->user)
        ->getJson("/api/admin/address-block-groups/{$pool->id}")
        ->assertOk()
        ->assertJsonPath('data.nat_network', [
            'id' => $interface->id,
            'name' => 'natnet',
            'node_id' => $this->node->id,
            'node_name' => 'pve-01',
        ]);

    $this->actingAs($this->user)
        ->getJson('/api/admin/address-block-groups')
        ->assertOk()
        ->assertJsonPath('data.0.nat_network', null)
        ->assertJsonPath('data.1.nat_network.name', 'natnet');

    expect($other->fresh()->nat_network_id)->toBeNull();
});

it('does not attach a NAT network\'s pool anywhere else', function (): void {
    [, $pool] = natNetworkWithPool($this->node);
    $bridge = NetworkInterface::factory()->create(['node_id' => $this->node->id, 'name' => 'vmbr0']);

    $this->actingAs($this->user)
        ->postJson("/api/admin/address-block-groups/{$pool->id}/nodes", ['network_interface_id' => $bridge->id])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['network_interface_id' => 'This pool belongs to the NAT network natnet on pve-01.']);

    expect($pool->networkInterfaces()->pluck('name')->all())->toBe(['natnet']);
});

it('does not attach another pool to a NAT network', function (): void {
    [$interface] = natNetworkWithPool($this->node);
    $other = AddressBlockGroup::factory()->create();

    $this->actingAs($this->user)
        ->postJson("/api/admin/address-block-groups/{$other->id}/nodes", ['network_interface_id' => $interface->id])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['network_interface_id' => 'natnet is a NAT network, which only uses the pool made with it.']);

    expect($other->networkInterfaces()->count())->toBe(0);
});

it('does not detach or delete a NAT network\'s pool', function (): void {
    [, $pool] = natNetworkWithPool($this->node);

    $this->actingAs($this->user)
        ->deleteJson("/api/admin/address-block-groups/{$pool->id}/nodes/{$this->node->id}")
        ->assertConflict()
        ->assertJsonPath('code', 'nat_network_pool');

    $this->actingAs($this->user)
        ->deleteJson("/api/admin/address-block-groups/{$pool->id}")
        ->assertConflict()
        ->assertJsonPath('code', 'nat_network_pool');

    expect($pool->fresh())->not->toBeNull()
        ->and($pool->networkInterfaces()->count())->toBe(1);
});

it('does not add, delete or move a NAT network\'s block', function (): void {
    [, $pool, $block] = natNetworkWithPool($this->node);
    $blocks = "/api/admin/address-block-groups/{$pool->id}/address-blocks";
    $payload = [
        'name' => null,
        'description' => null,
        'base_ip' => '10.98.0.0',
        'gateway' => '10.98.0.1',
        'mac_address' => null,
        'prefix_length_from' => 24,
        'prefix_length_to' => 32,
    ];

    $this->actingAs($this->user)
        ->postJson($blocks, [...$payload, 'version' => 'ipv4', 'base_ip' => '10.97.0.0', 'gateway' => '10.97.0.1'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['base_ip' => 'Its block is the network’s range in Proxmox and can’t change.']);

    $this->actingAs($this->user)
        ->deleteJson("{$blocks}/{$block->id}")
        ->assertConflict()
        ->assertJsonPath('code', 'nat_network_pool');

    $this->actingAs($this->user)
        ->putJson("{$blocks}/{$block->id}", [...$payload, 'gateway' => '10.98.0.254'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('gateway');

    $this->actingAs($this->user)
        ->putJson("{$blocks}/{$block->id}", [...$payload, 'prefix_length_from' => 25])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('prefix_length_from');

    // Its name and description are Convoy's own.
    $this->actingAs($this->user)
        ->putJson("{$blocks}/{$block->id}", [...$payload, 'name' => 'Guests', 'description' => 'NAT guests'])
        ->assertOk();

    expect($pool->addressBlocks()->count())->toBe(1)
        ->and($block->fresh())
        ->name->toBe('Guests')
        ->gateway->toBe('10.98.0.1')
        ->prefix_length_from->toBe(24);
});

it('deletes a NAT network\'s pool with it even when it was attached elsewhere first', function (): void {
    $sdn = fakeSdn();
    [$interface, $pool] = natNetworkWithPool($this->node);
    $sdn->zones = $sdn->vnets = ['natnet'];
    // Attached before pools were locked to their NAT network.
    $pool->networkInterfaces()->attach(NetworkInterface::factory()->create(['node_id' => $this->node->id, 'name' => 'vmbr0'])->id);

    $this->actingAs($this->user)
        ->deleteJson("/api/admin/nodes/{$this->node->id}/network-interfaces/{$interface->id}")
        ->assertNoContent();

    expect($pool->fresh())->toBeNull();
});

it('says whether applying the network runs commands of the node\'s own again', function (array $interface, bool $reruns): void {
    fakeSdn(['GET /api2/json/nodes/pve-01/network' => Http::response(['data' => [['iface' => 'vmbr0'], $interface]])]);

    $this->actingAs($this->user)
        ->getJson("/api/admin/nodes/{$this->node->id}/network-interfaces/nat")
        ->assertOk()
        ->assertJsonPath('data.reruns_commands', $reruns);
})->with([
    'a port forward' => [['iface' => 'eno1', 'options' => ["post-up iptables -t nat -A PREROUTING -p tcp --dport 21025 -j DNAT --to 10.0.0.2:22\n"]], true],
    'other options' => [['iface' => 'eno1', 'options' => ["ethtool-offload-tso off\n"], 'options6' => []], false],
]);

it('keeps the servers of a new network apart, unless they should reach each other', function (array $extra, bool $isIsolated): void {
    $sdn = fakeSdn();

    $this->actingAs($this->user)
        ->postJson("/api/admin/nodes/{$this->node->id}/network-interfaces/nat", ['name' => 'natnet', 'cidr' => '10.98.0.0/24', ...$extra])
        ->assertCreated()
        ->assertJsonPath('data.is_isolated', $isIsolated);

    expect($sdn->isolated)->toBe(['natnet' => $isIsolated]);
})->with([
    'by default' => [[], true],
    'asked for' => [['is_isolated' => true], true],
    'not wanted' => [['is_isolated' => false], false],
]);

it('changes whether the servers of a network reach each other', function (): void {
    $sdn = fakeSdn();
    $network = NetworkInterface::create(['node_id' => $this->node->id, 'name' => 'natnet', 'sdn_zone' => 'natnet']);
    $url = "/api/admin/nodes/{$this->node->id}/network-interfaces/{$network->id}";

    // One from before the setting stays as it is until someone changes it.
    $this->actingAs($this->user)->putJson($url, ['name' => 'natnet', 'description' => 'Shared'])
        ->assertOk()
        ->assertJsonPath('data.is_isolated', false);
    expect($sdn->isolated)->toBe([]);

    $this->putJson($url, ['name' => 'natnet', 'is_isolated' => true])
        ->assertOk()
        ->assertJsonPath('data.is_isolated', true);
    expect($sdn->isolated)->toBe(['natnet' => true])
        ->and($sdn->calls)->toContain('PUT /api2/json/cluster/sdn')
        ->and(AuditLog::query()->forEvent(AuditEvent::ADMIN_NODE_INTERFACE_UPDATED)->latest('id')->first()->properties->get('changed'))->toBe(['is_isolated']);
    // Anchor has its part in it.
    Queue::assertPushed(ReconcileNodeAccessJob::class, 1);

    $this->putJson($url, ['name' => 'natnet', 'is_isolated' => false])->assertOk();
    expect($sdn->isolated)->toBe(['natnet' => false]);
});

it('takes the change back when Proxmox doesn\'t apply it', function (): void {
    $sdn = fakeSdn(exitStatus: 'reload failed');
    $network = NetworkInterface::create(['node_id' => $this->node->id, 'name' => 'natnet', 'sdn_zone' => 'natnet']);

    $this->actingAs($this->user)
        ->putJson("/api/admin/nodes/{$this->node->id}/network-interfaces/{$network->id}", ['name' => 'natnet', 'is_isolated' => true])
        ->assertStatus(502);

    expect($sdn->isolated)->toBe(['natnet' => false])
        ->and($network->refresh()->is_isolated)->toBeFalse();
});

it('says when Proxmox is too old to keep servers apart', function (): void {
    $sdn = fakeSdn(['POST /api2/json/cluster/sdn/vnets' => Http::response([
        'message' => 'Parameter verification failed.',
        'errors' => ['isolate-ports' => 'property is not defined in schema and the schema does not allow additional properties'],
    ], 400)]);

    $this->actingAs($this->user)
        ->postJson("/api/admin/nodes/{$this->node->id}/network-interfaces/nat", ['name' => 'natnet', 'cidr' => '10.98.0.0/24'])
        ->assertStatus(422)
        ->assertJsonPath('errors.is_isolated.0', 'Separating servers needs Proxmox VE 8.3 or later on this node. Update it, or let the servers reach each other.');

    // The zone made before it is gone again.
    expect($sdn->zones)->toBe([]);
});

it('refuses to keep servers apart on a bridge Convoy didn\'t make', function (): void {
    fakeSdn();
    $network = NetworkInterface::create(['node_id' => $this->node->id, 'name' => 'vmbr1']);

    $this->actingAs($this->user)
        ->putJson("/api/admin/nodes/{$this->node->id}/network-interfaces/{$network->id}", ['name' => 'vmbr1', 'is_isolated' => true])
        ->assertStatus(422)
        ->assertJsonValidationErrors('is_isolated');
});
