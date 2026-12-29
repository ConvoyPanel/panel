<?php

use App\Enums\Audit\AuditEvent;
use App\Enums\Network\AddressState;
use App\Enums\Network\AddressStateReason;
use App\Enums\Server\ServerLifecycle;
use App\Jobs\Server\SyncNetworkSettingsJob;
use App\Models\Address;
use App\Models\AddressBlock;
use App\Models\AddressBlockGroup;
use App\Models\AuditLog;
use App\Models\NetworkInterface;
use App\Models\Server;
use App\Services\Servers\ServerNetworkService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/**
 * A server on a bridge of its node, and a pool on that bridge with these
 * free addresses in it.
 *
 * @return array{0: Server, 1: array<string, Address>, 2: NetworkInterface}
 */
function serverWithPool(array $ips = ['203.0.113.10', '203.0.113.11', '203.0.113.12']): array
{
    [, $node, $server] = createServerModel();
    $interface = NetworkInterface::create(['node_id' => $node->id, 'name' => 'vmbr0']);
    $server->update(['network_interface_id' => $interface->id]);

    $group = AddressBlockGroup::factory()->create();
    $group->networkInterfaces()->attach($interface);
    $block = AddressBlock::factory()->create([
        'address_block_group_id' => $group->id,
        'base_ip' => '203.0.113.0',
        'gateway' => '203.0.113.1',
    ]);

    $addresses = collect($ips)->mapWithKeys(fn (string $ip) => [
        $ip => Address::factory()->create(['address_block_id' => $block->id, 'ip' => $ip]),
    ])->all();

    return [$server, $addresses, $interface];
}

function addressesUrl(Server $server, string $suffix = ''): string
{
    return "/api/admin/servers/{$server->uuid}/addresses{$suffix}";
}

beforeEach(fn () => Queue::fake());

it('adds free addresses from the server\'s bridge and writes them to the guest', function (): void {
    [$server, $addresses] = serverWithPool();

    $this->actingAs(admin())
        ->postJson(addressesUrl($server), ['address_ids' => [$addresses['203.0.113.11']->id, $addresses['203.0.113.10']->id]])
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.ip', '203.0.113.10')
        ->assertJsonPath('data.0.is_primary', true)
        ->assertJsonPath('data.1.is_primary', false);

    expect($server->refresh()->primary_ipv4_address_id)->toBe($addresses['203.0.113.10']->id)
        ->and($addresses['203.0.113.11']->refresh()->state)->toBe(AddressState::Assigned)
        ->and(AuditLog::query()->forEvent(AuditEvent::ADMIN_SERVER_ADDRESSES_ADDED)->sole()->properties->all())
        ->toMatchArray(['addresses' => ['203.0.113.10', '203.0.113.11']]);

    Queue::assertPushed(SyncNetworkSettingsJob::class, fn ($job) => $job->server->is($server));
});

it('keeps the primary address when more are added', function (): void {
    [$server, $addresses] = serverWithPool();
    $this->actingAs(admin())->postJson(addressesUrl($server), ['address_ids' => [$addresses['203.0.113.12']->id]])->assertOk();

    $this->actingAs(admin())
        ->postJson(addressesUrl($server), ['address_ids' => [$addresses['203.0.113.10']->id]])
        ->assertOk();

    expect($server->refresh()->primary_ipv4_address_id)->toBe($addresses['203.0.113.12']->id);
});

it('refuses addresses the server can\'t take', function (Closure $address, string $message): void {
    [$server, $addresses] = serverWithPool();
    $address = $address($server, $addresses);

    $this->actingAs(admin())
        ->postJson(addressesUrl($server), ['address_ids' => [$address->id]])
        ->assertUnprocessable()
        ->assertJsonPath('errors', fn (array $errors) => str_contains(json_encode($errors), $message));

    Queue::assertNothingPushed();
})->with([
    'held by another server' => [
        function (Server $server, array $addresses) {
            [, , $other] = createServerModel();
            $addresses['203.0.113.10']->update(['server_id' => $other->id, 'state' => AddressState::Assigned]);

            return $addresses['203.0.113.10'];
        },
        '203.0.113.10 is in use by another server.',
    ],
    'reserved' => [
        function (Server $server, array $addresses) {
            $addresses['203.0.113.10']->update(['state' => AddressState::Reserved, 'state_reason' => AddressStateReason::Admin]);

            return $addresses['203.0.113.10'];
        },
        '203.0.113.10 is reserved.',
    ],
    'on another bridge' => [
        function (Server $server) {
            $interface = NetworkInterface::create(['node_id' => $server->node_id, 'name' => 'vmbr1']);
            $group = AddressBlockGroup::factory()->create();
            $group->networkInterfaces()->attach($interface);
            $block = AddressBlock::factory()->create(['address_block_group_id' => $group->id, 'base_ip' => '198.51.100.0']);

            return Address::factory()->create(['address_block_id' => $block->id, 'ip' => '198.51.100.5']);
        },
        '198.51.100.5 isn\'t in a pool on this server\'s network interface.',
    ],
]);

it('moves the primary to another address when it is removed, and frees the address', function (): void {
    [$server, $addresses] = serverWithPool();
    $this->actingAs(admin())
        ->postJson(addressesUrl($server), ['address_ids' => [$addresses['203.0.113.10']->id, $addresses['203.0.113.11']->id]])
        ->assertOk();

    $this->actingAs(admin())
        ->deleteJson(addressesUrl($server, "/{$addresses['203.0.113.10']->id}"))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.ip', '203.0.113.11')
        ->assertJsonPath('data.0.is_primary', true);

    $freed = $addresses['203.0.113.10']->refresh();
    expect($server->refresh()->primary_ipv4_address_id)->toBe($addresses['203.0.113.11']->id)
        ->and($freed->server_id)->toBeNull()
        ->and($freed->state)->toBe(AddressState::Available);
});

it('leaves a server that gives up its last address with no primary', function (): void {
    [$server, $addresses] = serverWithPool();
    $this->actingAs(admin())->postJson(addressesUrl($server), ['address_ids' => [$addresses['203.0.113.10']->id]])->assertOk();

    $this->actingAs(admin())
        ->deleteJson(addressesUrl($server, "/{$addresses['203.0.113.10']->id}"))
        ->assertOk()
        ->assertJsonCount(0, 'data');

    expect($server->refresh()->primary_ipv4_address_id)->toBeNull();
});

it('makes an address the primary one', function (): void {
    [$server, $addresses] = serverWithPool();
    $this->actingAs(admin())
        ->postJson(addressesUrl($server), ['address_ids' => [$addresses['203.0.113.10']->id, $addresses['203.0.113.11']->id]])
        ->assertOk();

    $this->actingAs(admin())
        ->postJson(addressesUrl($server, "/{$addresses['203.0.113.11']->id}/primary"))
        ->assertOk()
        ->assertJsonPath('data.0.ip', '203.0.113.11')
        ->assertJsonPath('data.0.is_primary', true);

    expect($server->refresh()->primary_ipv4_address_id)->toBe($addresses['203.0.113.11']->id);
});

it('only reaches the server\'s own addresses', function (): void {
    [$server, $addresses] = serverWithPool();
    [, , $other] = createServerModel();
    $addresses['203.0.113.10']->update(['server_id' => $other->id, 'state' => AddressState::Assigned]);

    $this->actingAs(admin())
        ->deleteJson(addressesUrl($server, "/{$addresses['203.0.113.10']->id}"))
        ->assertNotFound();

    expect($addresses['203.0.113.10']->refresh()->server_id)->toBe($other->id);
});

it('refuses a change while the server is installing', function (): void {
    [$server, $addresses] = serverWithPool();
    $server->update(['lifecycle' => ServerLifecycle::INSTALLING]);

    $this->actingAs(admin())
        ->postJson(addressesUrl($server), ['address_ids' => [$addresses['203.0.113.10']->id]])
        ->assertConflict()
        ->assertJsonPath('message', "The server is installing. Change its addresses once that's done.");
});

it('saves the change without a sync on a server with no operating system yet', function (): void {
    [$server, $addresses] = serverWithPool();
    $server->update(['lifecycle' => ServerLifecycle::DEFERRED_OS_SELECTION]);

    $this->actingAs(admin())
        ->postJson(addressesUrl($server), ['address_ids' => [$addresses['203.0.113.10']->id]])
        ->assertOk();

    expect($server->refresh()->primary_ipv4_address_id)->toBe($addresses['203.0.113.10']->id);
    Queue::assertNothingPushed();
});

it('lists the free addresses on one bridge of a node', function (): void {
    [$server, $addresses, $interface] = serverWithPool();
    $addresses['203.0.113.11']->update(['state' => AddressState::Reserved, 'state_reason' => AddressStateReason::Admin]);
    $other = NetworkInterface::create(['node_id' => $server->node_id, 'name' => 'vmbr1']);
    $group = AddressBlockGroup::factory()->create();
    $group->networkInterfaces()->attach($other);
    $block = AddressBlock::factory()->create(['address_block_group_id' => $group->id, 'base_ip' => '198.51.100.0']);
    Address::factory()->create(['address_block_id' => $block->id, 'ip' => '198.51.100.5']);

    $ips = $this->actingAs(admin())
        ->getJson("/api/admin/nodes/{$server->node_id}/addresses?filter[network_interface_id]={$interface->id}&filter[state]=available&sort=ip")
        ->assertOk()
        ->json('data.*.ip');

    expect($ips)->toBe(['203.0.113.10', '203.0.113.12']);
});

it('refuses a reserved address when a server is created', function (): void {
    // The storage's free space is read live; an empty list lets it through.
    fakeProxmox(['*/storage' => Http::response(['data' => []], 200)]);
    [$server, $addresses, $interface] = serverWithPool();
    $addresses['203.0.113.10']->update(['state' => AddressState::Reserved, 'state_reason' => AddressStateReason::Admin]);

    $this->actingAs(admin())
        ->postJson('/api/admin/servers', [
            'name' => 'web',
            'hostname' => 'web.example.com',
            'node_id' => $server->node_id,
            'storage_id' => $server->storage_id,
            'user_id' => $server->user_id,
            'limits' => [
                'cpu' => 1,
                'memory' => 1024 ** 3,
                'disk' => 10 * 1024 ** 3,
                'bandwidth' => -1,
                'backups' => ['count' => 0, 'size' => 0],
                'network_interface_id' => $interface->id,
                'addresses_ipv4_count' => 0,
                'addresses_ipv6_count' => 0,
                'addresses' => [$addresses['203.0.113.10']->id],
            ],
            'deferred_os_selection' => true,
            'should_start_on_completion' => false,
        ])
        ->assertUnprocessable()
        ->assertJsonPath('errors', fn (array $errors) => str_contains(json_encode($errors), '203.0.113.10 is reserved.'));
});

it('creates a server with the addresses picked for it', function (): void {
    fakeProxmox(['*/storage' => Http::response(['data' => []], 200)]);
    [$server, $addresses, $interface] = serverWithPool();

    $uuid = $this->actingAs(admin())
        ->postJson('/api/admin/servers', [
            'vmid' => 12345,
            'name' => 'web',
            'hostname' => 'web.example.com',
            'node_id' => $server->node_id,
            'storage_id' => $server->storage_id,
            'user_id' => $server->user_id,
            'limits' => [
                'cpu' => 1,
                'memory' => 1024 ** 3,
                'disk' => 10 * 1024 ** 3,
                'bandwidth' => -1,
                'backups' => ['count' => 0, 'size' => 0],
                'network_interface_id' => $interface->id,
                'addresses_ipv4_count' => 0,
                'addresses_ipv6_count' => 0,
                'addresses' => [$addresses['203.0.113.12']->id, $addresses['203.0.113.10']->id],
            ],
            'deferred_os_selection' => true,
            'should_start_on_completion' => false,
        ])
        ->assertCreated()
        ->json('data.uuid');

    $created = Server::query()->where('uuid', $uuid)->sole();
    expect($created->addresses()->pluck('ip')->sort()->values()->all())->toBe(['203.0.113.10', '203.0.113.12'])
        ->and($addresses['203.0.113.11']->refresh()->server_id)->toBeNull();
});

it('tells the customer which address cloud-init sets up', function (): void {
    [$server, $addresses] = serverWithPool();
    $held = [$addresses['203.0.113.12'], $addresses['203.0.113.10']];
    app(ServerNetworkService::class)->syncAddresses($server, $held);
    $server->update(['primary_ipv4_address_id' => $addresses['203.0.113.12']->id]);

    $this->actingAs($server->user)
        ->getJson("/api/client/v1/servers/{$server->uuid}/addresses")
        ->assertOk()
        ->assertJsonPath('data.0.ip', '203.0.113.10')
        ->assertJsonPath('data.0.is_primary', false)
        ->assertJsonPath('data.1.ip', '203.0.113.12')
        ->assertJsonPath('data.1.is_primary', true);
});
