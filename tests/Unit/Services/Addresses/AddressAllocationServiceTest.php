<?php

use App\Actions\Ipam\GenerateAddressesAction;
use App\Enums\Network\AddressState;
use App\Enums\Network\AddressStateReason;
use App\Enums\Network\AddressVersion;
use App\Exceptions\Service\Address\InsufficientAddressesException;
use App\Models\Address;
use App\Models\AddressBlock;
use App\Models\AddressBlockGroup;
use App\Models\AddressBlockGroupToInterface;
use App\Models\NetworkInterface;
use App\Models\Node;
use App\Models\Server;
use App\Services\Addresses\AddressAllocationService;
use Illuminate\Support\Facades\DB;

/**
 * Build a network interface wired to one address block group holding a single block, then
 * pre-materialize $free unassigned rows (and optionally $assigned rows already taken by a server).
 *
 * @return array{interface: NetworkInterface, block: AddressBlock}
 */
function interfaceWithBlock(AddressVersion $version, int $free, int $assigned = 0): array
{
    $node = Node::factory()->create();
    $group = AddressBlockGroup::factory()->create();
    $interface = NetworkInterface::create(['node_id' => $node->id, 'name' => 'vmbr0']);
    AddressBlockGroupToInterface::create([
        'address_block_group_id' => $group->id,
        'network_interface_id' => $interface->id,
    ]);

    $factory = AddressBlock::factory()->for($group);
    $block = ($version === AddressVersion::IPv6 ? $factory->ipv6() : $factory)->create();

    $octet = 1;
    for ($i = 0; $i < $free; $i++) {
        Address::factory()->for($block)->create([
            'ip' => addressAt($version, $octet++),
            'server_id' => null,
        ]);
    }

    if ($assigned > 0) {
        $server = Server::factory()->for($node)->create();
        for ($i = 0; $i < $assigned; $i++) {
            Address::factory()->for($block)->create([
                'ip' => addressAt($version, $octet++),
                'server_id' => $server->id,
            ]);
        }
    }

    return ['interface' => $interface, 'block' => $block];
}

function addressAt(AddressVersion $version, int $n): string
{
    return $version === AddressVersion::IPv6 ? sprintf('2001:db8::%x', $n) : "10.0.0.$n";
}

/** The allocator reserves rows with a row lock, so it must run inside a transaction (like its caller). */
function allocate(int $interfaceId, int $v4, int $v6)
{
    return DB::transaction(fn () => app(AddressAllocationService::class)->handle($interfaceId, $v4, $v6));
}

it('allocates the requested number of free IPv4 addresses from pre-materialized rows', function (): void {
    ['interface' => $interface] = interfaceWithBlock(AddressVersion::IPv4, free: 5);

    $allocated = allocate($interface->id, 3, 0);

    expect($allocated)->toHaveCount(3)
        ->and($allocated->every(fn (Address $a) => $a->server_id === null))->toBeTrue()
        // addressBlock is eager-loaded so ServerCreationService can read $address->version.
        ->and($allocated->every(fn (Address $a) => $a->relationLoaded('addressBlock')))->toBeTrue();
});

it('allocates a mix of IPv4 and IPv6 across the same interface', function (): void {
    $node = Node::factory()->create();
    $group = AddressBlockGroup::factory()->create();
    $interface = NetworkInterface::create(['node_id' => $node->id, 'name' => 'vmbr0']);
    AddressBlockGroupToInterface::create([
        'address_block_group_id' => $group->id,
        'network_interface_id' => $interface->id,
    ]);

    $v4 = AddressBlock::factory()->for($group)->create();
    $v6 = AddressBlock::factory()->for($group)->ipv6()->create();
    Address::factory()->count(4)->for($v4)->sequence(fn ($s) => ['ip' => "10.0.0.{$s->index}", 'server_id' => null])->create();
    Address::factory()->count(4)->for($v6)->sequence(fn ($s) => ['ip' => sprintf('2001:db8::%x', $s->index), 'server_id' => null])->create();

    $allocated = allocate($interface->id, 2, 3);

    expect($allocated)->toHaveCount(5);
    expect($allocated->filter(fn (Address $a) => $a->version === AddressVersion::IPv4))->toHaveCount(2);
    expect($allocated->filter(fn (Address $a) => $a->version === AddressVersion::IPv6))->toHaveCount(3);
});

it('skips addresses already assigned to a server', function (): void {
    ['interface' => $interface, 'block' => $block] = interfaceWithBlock(AddressVersion::IPv4, free: 2, assigned: 3);

    $allocated = allocate($interface->id, 2, 0);

    expect($allocated)->toHaveCount(2)
        ->and($allocated->every(fn (Address $a) => $a->server_id === null))->toBeTrue();

    // Only the two free rows were handed out; nothing new was created.
    expect(Address::where('address_block_id', $block->id)->count())->toBe(5);
});

it('never hands out a reserved address', function (): void {
    ['interface' => $interface, 'block' => $block] = interfaceWithBlock(AddressVersion::IPv4, free: 1);
    // Reserve the one other address in the block so only the reserved one could satisfy a 2nd request.
    Address::factory()->for($block)->create(['ip' => '10.0.0.99', 'state' => AddressState::Reserved]);

    // One available row exists, so a request for 1 succeeds but a request for 2 must fail — the
    // reserved row is not eligible.
    expect(allocate($interface->id, 1, 0))->toHaveCount(1);
    expect(fn () => allocate($interface->id, 2, 0))->toThrow(InsufficientAddressesException::class);
});

it('throws when there are not enough free addresses', function (): void {
    ['interface' => $interface, 'block' => $block] = interfaceWithBlock(AddressVersion::IPv4, free: 2);
    $block->addressBlockGroup->update(['name' => 'public']);

    expect(fn () => allocate($interface->id, 3, 0))->toThrow(
        InsufficientAddressesException::class,
        'The pool public has 2 of the 3 IPv4 addresses needed. '
        ."Not every address of {$block->base_ip}/{$block->prefix_length_from} is generated. Generate the rest on its page.",
    );

    app(GenerateAddressesAction::class)->execute($block);
    $block->addresses()->update(['state' => AddressState::Reserved]);

    expect(fn () => allocate($interface->id, 1, 0))
        ->toThrow(InsufficientAddressesException::class, 'The pool public has no free IPv4 addresses.');
});

it('throws when the interface has no block of the requested version', function (): void {
    // IPv4-only interface asked for an IPv6 address.
    ['interface' => $interface] = interfaceWithBlock(AddressVersion::IPv4, free: 5);

    expect(fn () => allocate($interface->id, 0, 1))->toThrow(
        InsufficientAddressesException::class,
        "No pool attached to {$interface->name} on {$interface->node->name} has IPv6 addresses.",
    );
});

it('hands out the numerically-lowest free IP first (inet ordering, not lexical)', function (): void {
    ['interface' => $interface, 'block' => $block] = interfaceWithBlock(AddressVersion::IPv4, free: 0);

    // Insert .10 before .2 so row id order is the reverse of numeric IP order. With a text column
    // ORDER BY ip would return '10.0.0.10' first ('1' < '2' lexically); with inet it returns '.2'.
    Address::factory()->for($block)->create(['ip' => '10.0.0.10', 'server_id' => null]);
    Address::factory()->for($block)->create(['ip' => '10.0.0.2', 'server_id' => null]);

    $allocated = allocate($interface->id, 1, 0);

    expect($allocated->first()->ip)->toBe('10.0.0.2');
});

it('never materializes new rows for a dense block (pure consume)', function (): void {
    ['interface' => $interface, 'block' => $block] = interfaceWithBlock(AddressVersion::IPv4, free: 4);

    allocate($interface->id, 2, 0);

    expect(Address::where('address_block_id', $block->id)->count())->toBe(4);
});

/**
 * Build an interface wired to a single sparse block (too large to pre-materialize).
 *
 * @return array{interface: NetworkInterface, block: AddressBlock, node: Node}
 */
function interfaceWithSparseBlock(AddressVersion $version, string $baseIp, int $from): array
{
    $node = Node::factory()->create();
    $group = AddressBlockGroup::factory()->create();
    $interface = NetworkInterface::create(['node_id' => $node->id, 'name' => 'vmbr0']);
    AddressBlockGroupToInterface::create([
        'address_block_group_id' => $group->id,
        'network_interface_id' => $interface->id,
    ]);
    $block = AddressBlock::factory()->for($group)->create([
        'base_ip' => $baseIp,
        // No gateway so system-reservations are just the network/anycast address (deterministic).
        'gateway' => null,
        'prefix_length_from' => $from,
        'prefix_length_to' => $version === AddressVersion::IPv6 ? 128 : 32,
    ]);

    return ['interface' => $interface, 'block' => $block, 'node' => $node];
}

it('mints fresh addresses from a sparse IPv4 block instead of pre-materializing it', function (): void {
    ['interface' => $interface, 'block' => $block] = interfaceWithSparseBlock(AddressVersion::IPv4, '10.0.0.0', 8);
    expect($block->isSparse())->toBeTrue();

    $allocated = allocate($interface->id, 3, 0);

    // .0 (network) is auto-reserved, so minting starts at .1 — on demand, not 2^24 rows.
    expect($allocated->pluck('ip')->all())->toBe(['10.0.0.1', '10.0.0.2', '10.0.0.3']);
    // 3 minted + the reserved network row.
    expect(Address::where('address_block_id', $block->id)->count())->toBe(4);
    $network = Address::where('ip', '10.0.0.0')->first();
    expect($network->state)->toBe(AddressState::Reserved)
        ->and($network->state_reason)->toBe(AddressStateReason::System);
});

it('mints single addresses with the block\'s own prefix, not /32 or /128', function (AddressVersion $version, string $baseIp, int $from): void {
    ['interface' => $interface] = interfaceWithSparseBlock($version, $baseIp, $from);

    $allocated = $version === AddressVersion::IPv4 ? allocate($interface->id, 1, 0) : allocate($interface->id, 0, 1);

    expect((int) $allocated->sole()->prefix_length)->toBe($from)
        ->and(Address::query()->distinct()->pluck('prefix_length')->map(fn ($p) => (int) $p)->all())->toBe([$from]);
})->with([
    'IPv4' => [AddressVersion::IPv4, '10.0.0.0', 8],
    'IPv6' => [AddressVersion::IPv6, '2001:db8::', 48],
]);

it('mints from a sparse IPv6 block without materializing the address space', function (): void {
    ['interface' => $interface, 'block' => $block] = interfaceWithSparseBlock(AddressVersion::IPv6, '2001:db8::', 48);
    expect($block->isSparse())->toBeTrue();

    $allocated = allocate($interface->id, 0, 2);

    // 2001:db8:: (subnet-router anycast) is auto-reserved, so minting starts at ::1.
    expect($allocated->pluck('ip')->all())->toBe(['2001:db8::1', '2001:db8::2']);
    expect(Address::where('address_block_id', $block->id)->count())->toBe(3);
});

it('reclaims a freed row before minting new ones in a sparse block', function (): void {
    ['interface' => $interface, 'block' => $block, 'node' => $node] =
        interfaceWithSparseBlock(AddressVersion::IPv4, '10.0.0.0', 8);

    // Prior history: .5 is assigned (the current high-water mark), .1 was freed and is reclaimable.
    $server = Server::factory()->for($node)->create();
    Address::factory()->for($block)->create(['ip' => '10.0.0.5', 'server_id' => $server->id]);
    Address::factory()->for($block)->create(['ip' => '10.0.0.1', 'server_id' => null]);

    $allocated = allocate($interface->id, 2, 0);

    // Reclaim grabs the freed .1; minting takes the lowest unit with no row, .2.
    expect($allocated->pluck('ip')->sort()->values()->all())->toBe(['10.0.0.1', '10.0.0.2']);
});

it('mints under an address that was typed or imported high in a sparse block', function (): void {
    ['interface' => $interface, 'block' => $block] = interfaceWithSparseBlock(AddressVersion::IPv4, '10.0.0.0', 8);

    // In the block's last usable unit. Taking the unit after the highest row
    // would hand out the broadcast next and then call the block full.
    Address::factory()->for($block)->create(['ip' => '10.255.255.254']);
    Address::factory()->for($block)->create(['ip' => '10.0.0.1', 'state' => AddressState::Assigned, 'server_id' => Server::factory()->create()->id]);

    expect(allocate($interface->id, 3, 0)->pluck('ip')->sort()->values()->all())
        ->toBe(['10.0.0.2', '10.0.0.3', '10.255.255.254']);
});

it('never mints the broadcast of a sparse IPv4 block', function (): void {
    ['interface' => $interface, 'block' => $block] = interfaceWithSparseBlock(AddressVersion::IPv4, '10.0.0.0', 8);
    Address::factory()->for($block)->create(['ip' => '10.255.255.253', 'state' => AddressState::Assigned, 'server_id' => Server::factory()->create()->id]);
    Address::factory()->for($block)->create(['ip' => '10.255.255.254', 'state' => AddressState::Assigned, 'server_id' => Server::factory()->create()->id]);

    $allocated = allocate($interface->id, 1, 0);

    expect($allocated->pluck('ip')->all())->toBe(['10.0.0.1'])
        ->and(Address::where('ip', '10.255.255.255')->exists())->toBeFalse();
});
