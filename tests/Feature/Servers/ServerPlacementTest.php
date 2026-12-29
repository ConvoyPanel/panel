<?php

use App\Models\Address;
use App\Models\AddressBlock;
use App\Models\AddressBlockGroup;
use App\Models\NetworkInterface;
use App\Models\Node;
use App\Models\Server;
use App\Models\Storage;
use App\Models\User;
use App\Services\Api\CreateApplicationTokenService;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;

/**
 * Where a server goes when the request leaves it to the panel, down to the VLAN: taken when it's
 * the only one with addresses, asked for between several.
 */
const PLACEMENT_GIB = 1024 ** 3;

beforeEach(function (): void {
    Http::fake([
        '*/api2/json/cluster/nextid*' => Http::response(['data' => 12345]),
        '*/api2/json/cluster/resources*' => Http::response(['data' => []]),
        '*/api2/json/nodes/*/storage' => Http::response(['data' => []]),
        '*' => Http::response(['data' => 'dummy-upid']),
    ]);
    Bus::fake();

    $this->admin = User::factory()->create(['is_root_admin' => true]);
    $this->owner = User::factory()->create();
    $this->node = placementNode('us-west');
    $this->bridge = placementBridge($this->node);
    $this->withToken(app(CreateApplicationTokenService::class)->handle($this->admin, 'billing')->plainTextToken);
});

function placementNode(string $name, array $attributes = []): Node
{
    $node = Node::factory()->create(['display_name' => $name, 'tags' => ['fra'], ...$attributes]);
    $node->storages()->attach(Storage::factory()->create());

    return $node;
}

/** @param  list<int>  $vlans */
function placementBridge(Node $node, array $vlans = [10, 20], array $attributes = []): NetworkInterface
{
    $bridge = NetworkInterface::factory()->for($node)->create([
        'name' => 'vmbr0', 'is_vlan_aware' => true, 'allowed_vlan_tags' => '2-4094', ...$attributes,
    ]);

    foreach ($vlans as $tag) {
        $bridge->vlans()->create(['tag' => $tag]);
    }

    return $bridge;
}

/** A /29 with `$free` free addresses, for servers on the VLAN, or on any with none given. */
function placementPool(NetworkInterface $bridge, ?int $vlan, int $free = 3): AddressBlockGroup
{
    $third = AddressBlock::query()->count() + 1;
    $pool = AddressBlockGroup::factory()->create();
    $pool->networkInterfaces()->attach($bridge, ['vlan_tag' => $vlan]);
    $block = AddressBlock::factory()->for($pool)->create([
        'base_ip' => "10.9.{$third}.0", 'gateway' => "10.9.{$third}.1", 'prefix_length_from' => 29, 'prefix_length_to' => 32,
    ]);

    foreach (range(0, 7) as $host) {
        Address::factory()->for($block)->create([
            'ip' => "10.9.{$third}.{$host}",
            'state' => $host >= 2 && $host < 2 + $free ? 'available' : 'reserved',
        ]);
    }

    return $pool;
}

function placeServer(array $overrides = [], array $limits = [])
{
    return test()->postJson('/api/application/v1/servers', array_filter(array_replace([
        'user_id' => test()->owner->id,
        'hostname' => 'web-1',
        'name' => 'Web 1',
        'node_tags' => ['fra'],
        'deferred_os_selection' => true,
        'should_start_on_completion' => false,
        'limits' => array_replace([
            'cpu' => 1,
            'memory' => PLACEMENT_GIB,
            'disk' => 10 * PLACEMENT_GIB,
            'bandwidth' => -1,
            'addresses_ipv4_count' => 1,
            'addresses_ipv6_count' => 0,
            'backups' => ['count' => -1, 'size' => -1],
        ], $limits),
    ], $overrides), fn (mixed $value) => $value !== null));
}

it('puts a server on the only VLAN with free addresses', function (): void {
    placementPool($this->bridge, 10, free: 0);
    placementPool($this->bridge, 20);

    placeServer()->assertCreated();

    $server = Server::query()->with('addresses')->sole();
    expect($server->vlan_tag)->toBe(20)
        ->and($server->network_interface_id)->toBe($this->bridge->id)
        ->and($server->addresses->sole()->ip)->toStartWith('10.9.2.');
});

it('asks which VLAN when several have free addresses', function (bool $namesNode): void {
    $placement = $namesNode ? ['node_id' => $this->node->id, 'node_tags' => null] : [];
    placementPool($this->bridge, 10);
    placementPool($this->bridge, 20);

    placeServer($placement)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['limits.vlan_tag' => 'Choose a network. On us-west, VLAN 10 and VLAN 20 have enough free addresses.'])
        ->assertJsonCount(1, 'errors');

    placeServer($placement, ['vlan_tag' => 20])->assertCreated();

    expect(Server::query()->sole()->vlan_tag)->toBe(20);
})->with([
    'by tag' => [false],
    'on a node' => [true],
]);

it('names the bridge when the VLANs are on several', function (): void {
    placementPool($this->bridge, 10);
    placementPool(placementBridge($this->node, [30], ['name' => 'vmbr1']), 30);

    placeServer()->assertJsonValidationErrors([
        'limits.vlan_tag' => 'Choose a network. On us-west, VLAN 10 (vmbr0) and VLAN 30 (vmbr1) have enough free addresses.',
    ]);
});

it('keeps to the bridge\'s own network while it has addresses', function (): void {
    placementPool($this->bridge, 20);
    $own = placementPool($this->bridge, 10, free: 1);
    $this->bridge->update(['vlan_tag' => 10]);

    placeServer()->assertCreated();

    $first = Server::query()->with('addresses')->sole();
    expect($first->vlan_tag)->toBeNull()
        ->and($first->addresses->sole()->ip)->toStartWith('10.9.2.');

    // Its only address is gone, so the next server goes to the other VLAN.
    placeServer(['hostname' => 'web-2'])->assertCreated();
    expect(Server::query()->latest('id')->first()->vlan_tag)->toBe(20)
        ->and($own->addresses()->where('state', 'available')->count())->toBe(0);
});

it('takes a null VLAN next to a bridge for the bridge\'s own network', function (): void {
    placementPool($this->bridge, 20);
    $named = ['network_interface_id' => $this->bridge->id];

    placeServer(['node_id' => $this->node->id], [...$named, 'vlan_tag' => null])
        ->assertJsonValidationErrors(['limits.network_interface_id' => 'does not have enough available IP addresses']);

    placeServer(['node_id' => $this->node->id], $named)->assertCreated();
    expect(Server::query()->sole()->vlan_tag)->toBe(20);
});

it('goes on to the next node when the emptiest has no addresses or storage', function (): void {
    placementPool($this->bridge, 10);
    // Both emptier than us-west, which has a server on it already.
    Server::factory()->for($this->node)->create(['memory' => 8 * PLACEMENT_GIB]);
    placementBridge(placementNode('us-east'));
    $full = Node::factory()->create(['display_name' => 'us-central', 'tags' => ['fra']]);
    placementPool(placementBridge($full), 10);

    placeServer()->assertCreated()->assertJsonPath('data.node_id', $this->node->id);
});

it('says what is missing on each node', function (): void {
    Server::factory()->for($this->node)->create(['memory' => 8 * PLACEMENT_GIB]);
    Node::factory()->create(['display_name' => 'us-central', 'tags' => ['fra']]);

    placeServer()->assertJsonValidationErrors([
        'node_tags' => 'No node with these tags has room for this server. No storage on us-central has room for the disk. No network on us-west has enough free addresses.',
    ]);

    // The nodes that aren't looked at any further for their CPU and memory are named too.
    $this->node->update(['is_accepting_servers' => false]);
    Node::query()->where('display_name', 'us-central')->update(['cpu_count' => 0]);
    Node::factory()->create(['display_name' => 'us-east', 'tags' => ['fra'], 'memory' => 16 * 1024 ** 2]);

    $message = placeServer()->assertUnprocessable()->json('errors.node_tags.0');
    expect($message)
        ->toStartWith('No node with these tags has room for this server. ')
        ->toContain('us-west takes no new servers.', "us-central doesn't have enough free vCPUs.", "us-east doesn't have enough free memory.");

    $this->node->update(['is_accepting_servers' => true]);

    placeServer(['node_id' => $this->node->id])->assertJsonValidationErrors([
        'limits.network_interface_id' => 'No network on us-west has enough free addresses.',
    ]);
    placeServer(['node_id' => $this->node->id], ['vlan_tag' => 30])->assertJsonValidationErrors([
        'limits.network_interface_id' => 'No network interface on us-west has VLAN 30.',
    ]);
});

it('counts only what can be given out as free', function (): void {
    placementPool($this->bridge, 10, free: 2);
    $pool = placementPool($this->bridge, 20, free: 0);
    AddressBlock::factory()->for($pool)->create([
        'base_ip' => '2001:db8::', 'gateway' => '2001:db8::1', 'prefix_length_from' => 64, 'prefix_length_to' => 128,
    ]);

    $this->getJson("/api/application/v1/servers/placement?node_id={$this->node->id}&addresses_ipv4_count=1&disk=".PLACEMENT_GIB)
        ->assertOk()
        ->assertJsonPath('data.node_id', $this->node->id)
        ->assertJsonPath('data.network.vlan_tag', 10)
        ->assertJsonPath('data.problem', null)
        ->assertJsonPath('data.networks.*.vlan_tag', [null, 10, 20])
        ->assertJsonPath('data.networks.*.free_ipv4_count', [0, 2, 0])
        ->assertJsonPath('data.networks.*.free_ipv6_count', [0, 0, null])
        ->assertJsonPath('data.networks.*.has_enough', [false, true, false]);

    // One chosen by hand is checked for the server, and the others stay listed to change to.
    $this->getJson("/api/application/v1/servers/placement?node_id={$this->node->id}&addresses_ipv4_count=1&network_interface_id={$this->bridge->id}&vlan_tag=")
        ->assertOk()
        ->assertJsonPath('data.network', null)
        ->assertJsonPath('data.problem', 'no_addresses')
        ->assertJsonCount(3, 'data.networks');

    // IPv6 only comes from the other one.
    $this->getJson('/api/application/v1/servers/placement?node_tags[]=FRA&addresses_ipv6_count=1')
        ->assertOk()
        ->assertJsonPath('data.network.vlan_tag', 20);
});

it('answers with the problem instead of failing', function (): void {
    placementPool($this->bridge, 10);
    placementPool($this->bridge, 20);

    $this->getJson('/api/application/v1/servers/placement?addresses_ipv4_count=1')
        ->assertOk()
        ->assertJsonPath('data.node_id', $this->node->id)
        ->assertJsonPath('data.network', null)
        ->assertJsonPath('data.problem', 'network_not_chosen');

    $this->getJson('/api/application/v1/servers/placement?node_tags[]=ams')
        ->assertOk()
        ->assertJsonPath('data.node_id', null)
        ->assertJsonPath('data.problem', null)
        ->assertJsonPath('data.message', 'No node has these tags.');
});
