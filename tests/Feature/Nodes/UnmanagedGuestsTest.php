<?php

use App\Data\Cluster\ServerResourceData;
use App\Enums\Network\AddressState;
use App\Jobs\Node\PollNodeStatusJob;
use App\Jobs\Node\ScanUnmanagedGuestsJob;
use App\Models\Address;
use App\Models\AddressBlock;
use App\Models\AddressBlockGroup;
use App\Models\NetworkInterface;
use App\Models\Node;
use App\Models\Server;
use App\Models\UnmanagedGuest;
use App\Services\Addresses\AddressAllocationService;
use App\Services\Nodes\UnmanagedGuestService;
use App\Support\Jobs\JobQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

function guestOn(string $node, int $vmid, array $extra = []): ServerResourceData
{
    return ServerResourceData::fromRaw([
        'id' => "qemu/{$vmid}", 'name' => "vm-{$vmid}", 'status' => 'running', 'vmid' => $vmid, 'node' => $node, ...$extra,
    ]);
}

beforeEach(function (): void {
    $this->node = Node::factory()->create(['name' => 'us-west', 'display_name' => 'us-west']);
    $this->guests = app(UnmanagedGuestService::class);
});

/** A pool on the node's bridge with one block, as `[NetworkInterface, AddressBlock]`. */
function poolOn(Node $node, array $block): array
{
    $interface = NetworkInterface::create(['node_id' => $node->id, 'name' => 'vmbr0']);
    $group = AddressBlockGroup::factory()->create();
    $group->networkInterfaces()->attach($interface);

    return [$interface, AddressBlock::factory()->for($group)->create(['gateway' => null, ...$block])];
}

it('records the VMs that no server is for, and forgets them again', function (): void {
    Server::factory()->create(['node_id' => $this->node->id, 'vmid' => 100]);
    Server::factory()->create(['node_id' => Node::factory()->create()->id, 'vmid' => 144]);

    $this->guests->record($this->node, null, collect([
        guestOn('us-west', 100),
        guestOn('us-west', 144),
        guestOn('us-west', 9000, ['template' => 1]),
        guestOn('other', 145),
    ]));

    expect(UnmanagedGuest::query()->pluck('vmid')->all())->toBe([144]);

    $this->actingAs(admin())
        ->getJson("/api/admin/nodes/{$this->node->id}/guests")
        ->assertJsonPath('data.unmanaged_count', 1);

    $this->guests->record($this->node, null, collect([guestOn('us-west', 100)]));

    expect(UnmanagedGuest::query()->count())->toBe(0);
});

it('reads their addresses, and reads them again a while later or for another VM', function (): void {
    Http::fake(['*/qemu/144/config' => Http::response(['data' => [
        'name' => 'ops-new',
        'ipconfig0' => 'ip=10.30.10.7/24,gw=10.30.10.1,ip6=auto',
        'ipconfig1' => 'ip=dhcp,ip6=2001:db8::7/64',
    ]])]);
    $this->guests->record($this->node, null, collect([guestOn('us-west', 144)]));

    expect($this->guests->needsScan($this->node))->toBeTrue();
    $this->guests->scan($this->node);

    expect(UnmanagedGuest::query()->sole()->addresses)->toBe(['10.30.10.7', '2001:db8::7'])
        ->and($this->guests->needsScan($this->node))->toBeFalse();

    $this->guests->record($this->node, null, collect([guestOn('us-west', 144, ['name' => 'another'])]));
    expect($this->guests->needsScan($this->node))->toBeTrue();

    $this->guests->scan($this->node);
    $this->travel(16)->minutes();
    expect($this->guests->needsScan($this->node))->toBeTrue();
});

it('keeps the addresses it knows when Proxmox refuses to show them', function (): void {
    Http::fake(['*' => Http::response(['message' => 'no'], 500)]);
    $guest = UnmanagedGuest::query()->create(['node_id' => $this->node->id, 'vmid' => 144, 'addresses' => ['10.30.10.7']]);

    $this->guests->scan($this->node);

    expect($guest->fresh())->addresses->toBe(['10.30.10.7'])->scanned_at->not->toBeNull();
});

it('queues the scan from the poll', function (): void {
    Queue::fake();
    Http::fake([
        '*/cluster/resources' => Http::response(['data' => [
            ['type' => 'qemu', 'id' => 'qemu/144', 'name' => 'ops-new', 'status' => 'running', 'vmid' => 144, 'node' => 'us-west'],
        ]]),
        ...answeringNode(),
        '*' => Http::response(['data' => []]),
    ]);

    app()->call([new PollNodeStatusJob($this->node->id), 'handle']);

    Queue::assertPushed(ScanUnmanagedGuestsJob::class, 1);
    Queue::assertPushedOn(JobQueue::SYNC, ScanUnmanagedGuestsJob::class);
});

it("doesn't give a server an address that a VM outside the panel uses", function (array $block, array $rows, string $used, string $expected): void {
    [$interface, $block] = poolOn($this->node, $block);
    foreach ($rows as $ip) {
        Address::factory()->for($block)->create(['ip' => $ip, 'server_id' => null, 'state' => AddressState::Available]);
    }

    // The same range on a node this pool isn't on is another network.
    UnmanagedGuest::query()->create(['node_id' => Node::factory()->create()->id, 'vmid' => 100, 'addresses' => [$expected]]);
    UnmanagedGuest::query()->create(['node_id' => $this->node->id, 'vmid' => 144, 'addresses' => [$used]]);

    $allocator = app(AddressAllocationService::class);
    $isIpv6 = str_contains($used, ':');

    expect($allocator->nextFree($block))->toBe($expected);

    $given = DB::transaction(fn () => $allocator->handle($interface->id, $isIpv6 ? 0 : 1, $isIpv6 ? 1 : 0));

    expect($given->sole()->ip)->toBe($expected);
})->with([
    'a row that looks free' => [
        ['base_ip' => '10.30.10.8', 'prefix_length_from' => 29, 'prefix_length_to' => 32],
        ['10.30.10.9', '10.30.10.10'], '10.30.10.9', '10.30.10.10',
    ],
    'one without a row' => [
        ['base_ip' => '2001:db8::', 'prefix_length_from' => 48, 'prefix_length_to' => 128],
        [], '2001:db8::1', '2001:db8::2',
    ],
    'part of a delegated prefix' => [
        ['base_ip' => '2001:db8::', 'prefix_length_from' => 40, 'prefix_length_to' => 64],
        [], '2001:db8::5', '2001:db8:0:1::',
    ],
]);

it('refuses such an address when an admin picks it', function (): void {
    [$interface, $block] = poolOn($this->node, ['base_ip' => '10.30.10.0']);
    $address = Address::factory()->for($block)->create(['ip' => '10.30.10.7', 'server_id' => null]);
    $server = Server::factory()->create(['node_id' => $this->node->id, 'network_interface_id' => $interface->id]);
    UnmanagedGuest::query()->create(['node_id' => $this->node->id, 'vmid' => 144, 'addresses' => ['10.30.10.7']]);

    $this->actingAs(admin())
        ->postJson("/api/admin/servers/{$server->id}/addresses", ['address_ids' => [$address->id]])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['address_ids.0' => "10.30.10.7 is used by VM 144 on us-west, which isn't in Convoy."]);

    expect($address->fresh()->server_id)->toBeNull();
});
