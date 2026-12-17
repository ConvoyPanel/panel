<?php

use App\Enums\Network\AddressState;
use App\Enums\Network\AddressStateReason;
use App\Models\Address;
use App\Models\AddressBlock;
use App\Models\AddressBlockGroup;
use App\Models\NetworkInterface;
use App\Models\Node;
use App\Models\Server;
use Illuminate\Support\Facades\Http;

/**
 * A node with a bridge, and a pool on that bridge.
 *
 * @return array{0: Node, 1: NetworkInterface, 2: AddressBlock}
 */
function bridgeWithPool(array $block): array
{
    $node = Node::factory()->create();
    $interface = NetworkInterface::create(['node_id' => $node->id, 'name' => 'vmbr0']);
    $group = AddressBlockGroup::factory()->create();
    $group->networkInterfaces()->attach($interface);

    return [$node, $interface, AddressBlock::factory()->for($group)->create($block)];
}

function resolveUrl(Node $node): string
{
    return "/api/admin/nodes/{$node->id}/addresses/resolve";
}

it('writes a free row for an IPv6 address the pool hasn\'t handed out yet', function () {
    [$node, $interface, $block] = bridgeWithPool([
        'base_ip' => '2001:db8::', 'gateway' => '2001:db8::1', 'prefix_length_from' => 48, 'prefix_length_to' => 128,
    ]);

    $this->actingAs(admin())
        ->postJson(resolveUrl($node), ['ip' => '2001:DB8::0050', 'network_interface_id' => $interface->id])
        ->assertOk()
        ->assertJsonPath('data.ip', '2001:db8::50')
        ->assertJsonPath('data.addressBlockId', $block->id)
        ->assertJsonPath('data.state', 'available');

    // Asking again finds the same row.
    $this->actingAs(admin())
        ->postJson(resolveUrl($node), ['ip' => '2001:db8::50', 'network_interface_id' => $interface->id])
        ->assertOk();
    expect(Address::query()->where('ip', '2001:db8::50')->count())->toBe(1);
});

it('returns the row a dense pool already has', function () {
    [$node, $interface, $block] = bridgeWithPool(['base_ip' => '203.0.113.0', 'gateway' => '203.0.113.1', 'prefix_length_from' => 24, 'prefix_length_to' => 32]);
    $row = Address::factory()->for($block)->create(['ip' => '203.0.113.20']);

    $this->actingAs(admin())
        ->postJson(resolveUrl($node), ['ip' => '203.0.113.20', 'network_interface_id' => $interface->id])
        ->assertOk()
        ->assertJsonPath('data.id', $row->id);
});

it('refuses an address the server can\'t take', function (Closure $setup, string $ip, string $message) {
    [$node, $interface, $block] = bridgeWithPool(['base_ip' => '203.0.113.0', 'gateway' => '203.0.113.1', 'prefix_length_from' => 24, 'prefix_length_to' => 32]);
    $setup($block, $node);

    $this->actingAs(admin())
        ->postJson(resolveUrl($node), ['ip' => $ip, 'network_interface_id' => $interface->id])
        ->assertUnprocessable()
        ->assertJsonPath('errors.ip.0', $message);
})->with([
    'not an address' => [fn () => null, 'banana', 'banana isn\'t a valid address.'],
    'outside the pools' => [fn () => null, '198.51.100.7', '198.51.100.7 isn\'t in a pool on this network interface.'],
    'the gateway' => [fn () => null, '203.0.113.1', '203.0.113.1 is the pool\'s network, broadcast or gateway address.'],
    'the broadcast' => [fn () => null, '203.0.113.255', '203.0.113.255 is the pool\'s network, broadcast or gateway address.'],
    'in use' => [
        fn (AddressBlock $block, Node $node) => Address::factory()->for($block)->create([
            'ip' => '203.0.113.9', 'server_id' => Server::factory()->for($node)->create()->id,
        ]),
        '203.0.113.9',
        '203.0.113.9 is in use by another server.',
    ],
    'reserved' => [
        fn (AddressBlock $block) => Address::factory()->for($block)->create([
            'ip' => '203.0.113.9', 'state' => AddressState::Reserved, 'state_reason' => AddressStateReason::Admin,
        ]),
        '203.0.113.9',
        '203.0.113.9 is reserved.',
    ],
]);

it('only looks in the pools on the chosen bridge', function () {
    [$node, $interface] = bridgeWithPool(['base_ip' => '203.0.113.0', 'prefix_length_from' => 24, 'prefix_length_to' => 32]);
    $other = NetworkInterface::create(['node_id' => $node->id, 'name' => 'vmbr1']);
    $group = AddressBlockGroup::factory()->create();
    $group->networkInterfaces()->attach($other);
    AddressBlock::factory()->for($group)->create(['base_ip' => '198.51.100.0', 'prefix_length_from' => 24, 'prefix_length_to' => 32]);

    $this->actingAs(admin())
        ->postJson(resolveUrl($node), ['ip' => '198.51.100.7', 'network_interface_id' => $interface->id])
        ->assertUnprocessable();

    // Without a bridge, any of the node's.
    $this->actingAs(admin())
        ->postJson(resolveUrl($node), ['ip' => '198.51.100.7'])
        ->assertOk();
});

it('refuses another node\'s bridge', function () {
    [$node] = bridgeWithPool(['base_ip' => '203.0.113.0', 'prefix_length_from' => 24, 'prefix_length_to' => 32]);
    [, $foreign] = bridgeWithPool(['base_ip' => '198.51.100.0', 'prefix_length_from' => 24, 'prefix_length_to' => 32]);

    $this->actingAs(admin())
        ->postJson(resolveUrl($node), ['ip' => '198.51.100.7', 'network_interface_id' => $foreign->id])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('network_interface_id');
});

it('lets a server be created with an address that was typed', function () {
    fakeProxmox(['*/storage' => Http::response(['data' => []], 200)]);
    [, $node, $server] = createServerModel();
    $interface = NetworkInterface::create(['node_id' => $node->id, 'name' => 'vmbr0']);
    $group = AddressBlockGroup::factory()->create();
    $group->networkInterfaces()->attach($interface);
    AddressBlock::factory()->for($group)->create(['base_ip' => '2001:db8::', 'gateway' => '2001:db8::1', 'prefix_length_from' => 48, 'prefix_length_to' => 128]);

    $id = $this->actingAs(admin())
        ->postJson(resolveUrl($node), ['ip' => '2001:db8::beef', 'network_interface_id' => $interface->id])
        ->json('data.id');

    $uuid = $this->actingAs(admin())
        ->postJson('/api/admin/servers', [
            'vmid' => 12345,
            'name' => 'web',
            'hostname' => 'web.example.com',
            'node_id' => $node->id,
            'storage_id' => $server->storage_id,
            'user_id' => $server->user_id,
            'limits' => [
                'cpu' => 1, 'memory' => 1024 ** 3, 'disk' => 10 * 1024 ** 3, 'bandwidth' => -1,
                'backups' => ['count' => 0, 'size' => 0],
                'network_interface_id' => $interface->id,
                'addresses_ipv4_count' => 0, 'addresses_ipv6_count' => 0,
                'addresses' => [$id],
            ],
            'deferred_os_selection' => true,
            'should_create_vm' => false,
            'should_start_on_completion' => false,
        ])
        ->assertCreated()
        ->json('data.uuid');

    expect(Server::query()->where('uuid', $uuid)->sole()->addresses()->pluck('ip')->all())->toBe(['2001:db8::beef']);
});
