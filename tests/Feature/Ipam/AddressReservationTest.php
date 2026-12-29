<?php

use App\Actions\Ipam\GenerateAddressesAction;
use App\Enums\Network\AddressState;
use App\Enums\Network\AddressStateReason;
use App\Models\Address;
use App\Models\AddressBlock;
use App\Models\AddressBlockGroup;
use App\Models\NetworkInterface;
use App\Models\Node;
use App\Models\Server;
use App\Models\Storage;
use App\Models\User;
use App\Services\Addresses\AddressAllocationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

beforeEach(function (): void {
    $this->admin = User::factory()->create(['is_root_admin' => true]);
    $this->group = AddressBlockGroup::factory()->create();
    $this->block = AddressBlock::factory()->for($this->group)->create([
        'base_ip' => '192.0.2.0',
        'gateway' => null,
        'prefix_length_from' => 24,
        'prefix_length_to' => 32,
    ]);
});

function reserveIn(AddressBlock $block, array $addresses, ?string $note = null): TestResponse
{
    return test()->actingAs(test()->admin)->postJson(
        "/api/admin/address-block-groups/{$block->address_block_group_id}/address-blocks/{$block->id}/addresses/reserve",
        ['addresses' => $addresses, ...($note !== null ? ['note' => $note] : [])],
    );
}

/** An IPv6 block, which has no rows until something takes an address. */
function onDemandBlock(AddressBlockGroup $group, array $attributes = []): AddressBlock
{
    return AddressBlock::factory()->for($group)->create([
        'base_ip' => '2001:db8::',
        'gateway' => '2001:db8::1',
        'prefix_length_from' => 64,
        'prefix_length_to' => 128,
        ...$attributes,
    ]);
}

function releaseUrl(Address $address): string
{
    return "/api/admin/address-block-groups/{$address->addressBlock->address_block_group_id}"
        ."/address-blocks/{$address->address_block_id}/addresses/{$address->id}/reserve";
}

it('reserves and unreserves an available address', function (): void {
    $address = Address::factory()->for($this->block)->create(['ip' => '192.0.2.50', 'state' => AddressState::Available]);

    reserveIn($this->block, [$address->ip])->assertSuccessful();
    expect($address->refresh()->state)->toBe(AddressState::Reserved)
        ->and($address->state_reason)->toBe(AddressStateReason::Admin);

    $this->actingAs($this->admin)->deleteJson(releaseUrl($address))->assertSuccessful();
    expect($address->refresh()->state)->toBe(AddressState::Available)
        ->and($address->state_reason)->toBeNull();
});

it('refuses to unreserve a system-reserved address', function (): void {
    $address = Address::factory()->for($this->block)->systemReserved()->create(['ip' => '192.0.2.0']);

    $this->actingAs($this->admin)->deleteJson(releaseUrl($address))
        ->assertStatus(409)
        ->assertJsonPath('code', 'address_reserved_by_system');

    expect($address->refresh()->state)->toBe(AddressState::Reserved)
        ->and($address->state_reason)->toBe(AddressStateReason::System);
});

it('refuses to reserve an assigned address', function (): void {
    $server = Server::factory()->for(Node::factory())->for(Storage::factory())->create();
    $address = Address::factory()->for($this->block)->create([
        'ip' => '192.0.2.51',
        'server_id' => $server->id,
    ]);

    reserveIn($this->block, [$address->ip])
        ->assertStatus(409)
        ->assertJsonPath('code', 'address_not_available');

    expect($address->refresh()->state)->toBe(AddressState::Assigned);
});

it('refuses to unreserve an address that is not reserved', function (): void {
    $address = Address::factory()->for($this->block)->create(['ip' => '192.0.2.52', 'state' => AddressState::Available]);

    $this->actingAs($this->admin)->deleteJson(releaseUrl($address))
        ->assertStatus(409)
        ->assertJsonPath('code', 'address_not_reserved');
});

it('rejects assigning a reserved address to a server', function (): void {
    $server = Server::factory()->for(Node::factory())->for(Storage::factory())->create();
    $address = Address::factory()->for($this->block)->create(['ip' => '192.0.2.53', 'state' => AddressState::Reserved]);

    $this->actingAs($this->admin)
        ->patchJson("/api/admin/address-block-groups/{$this->group->id}/address-blocks/{$this->block->id}/addresses/{$address->id}", [
            'server_id' => $server->id,
        ])
        ->assertStatus(422);

    expect($address->refresh()->state)->toBe(AddressState::Reserved);
});

it('auto-reserves the network, broadcast and gateway addresses when generating a dense block', function (): void {
    $block = AddressBlock::factory()->for($this->group)->create([
        'base_ip' => '198.51.100.0',
        'gateway' => '198.51.100.1',
        'prefix_length_from' => 24,
        'prefix_length_to' => 32,
    ]);

    app(GenerateAddressesAction::class)->execute($block);

    $reserved = Address::where('address_block_id', $block->id)
        ->where('state', AddressState::Reserved)
        ->pluck('ip')
        ->sort()
        ->values()
        ->all();

    expect($reserved)->toBe(['198.51.100.0', '198.51.100.1', '198.51.100.255']); // network, gateway, broadcast

    // ...and marks them as the panel's own reservations, so they can't be unreserved into the pool.
    expect(Address::where('address_block_id', $block->id)
        ->where('state', AddressState::Reserved)
        ->where('state_reason', AddressStateReason::System)
        ->count())->toBe(3);
});

it('keeps a note on a reserved address, and drops it on release', function (): void {
    $address = Address::factory()->for($this->block)->create(['ip' => '192.0.2.60', 'state' => AddressState::Available]);
    $updateUrl = str_replace('/reserve', '', releaseUrl($address));

    // An address that isn't reserved can't carry one.
    $this->actingAs($this->admin)->patchJson($updateUrl, ['note' => 'router'])
        ->assertJsonValidationErrors(['note' => 'Only a reserved address can carry a note.']);

    reserveIn($this->block, [$address->ip], '  core router ')->assertSuccessful();
    expect($address->refresh()->note)->toBe('core router');

    $this->actingAs($this->admin)->patchJson($updateUrl, ['note' => 'held for Acme'])
        ->assertOk()
        ->assertJsonPath('data.note', 'held for Acme')
        ->assertJsonPath('data.state', 'reserved');

    $this->actingAs($this->admin)->deleteJson(releaseUrl($address))->assertSuccessful();
    expect($address->refresh()->note)->toBeNull();
});

it('reserves an address an on-demand block has not handed out, and never hands it out after', function (): void {
    $block = onDemandBlock($this->group);

    reserveIn($block, ['2001:DB8::0002'], 'NAS')
        ->assertSuccessful()
        ->assertJsonPath('data', ['action' => 'reserve', 'affected' => 1, 'skipped' => 0]);

    $address = Address::query()->where('ip', '2001:db8::2')->sole();
    expect($address->state)->toBe(AddressState::Reserved)
        ->and($address->state_reason)->toBe(AddressStateReason::Admin)
        ->and($address->note)->toBe('NAS')
        // The pool's prefix, not /128: a guest given this address later has to reach its gateway.
        ->and((int) $address->prefix_length)->toBe(64);

    $interface = NetworkInterface::create(['node_id' => Node::factory()->create()->id, 'name' => 'vmbr0']);
    $this->group->networkInterfaces()->attach($interface);

    $handedOut = DB::transaction(fn () => app(AddressAllocationService::class)->handle($interface->id, 0, 2));
    expect($handedOut->pluck('ip')->all())->toBe(['2001:db8::3', '2001:db8::4']);
});

it('reserves a range, and skips what is taken in it', function (): void {
    $block = onDemandBlock($this->group);
    $server = Server::factory()->for(Node::factory())->for(Storage::factory())->create();
    Address::factory()->for($block)->create(['ip' => '2001:db8::12', 'server_id' => $server->id]);

    // ::12 is a server's; ::0 and ::1 are the panel's own.
    reserveIn($block, ['2001:db8::10-2001:db8::1f', '2001:db8::', '2001:db8::1', '2001:db8::10'], 'Routers')
        ->assertSuccessful()
        ->assertJsonPath('data.affected', 15)
        ->assertJsonPath('data.skipped', 3);

    expect(Address::query()->where('address_block_id', $block->id)->where('note', 'Routers')->count())->toBe(15)
        ->and(Address::query()->where('ip', '2001:db8::12')->sole()->state)->toBe(AddressState::Assigned)
        ->and(Address::query()->where('ip', '2001:db8::1')->sole()->state_reason)->toBe(AddressStateReason::System);
});

it('reserves whole sub-blocks where the block hands those out', function (): void {
    $block = onDemandBlock($this->group, ['prefix_length_from' => 40, 'prefix_length_to' => 64]);

    // An imported guest's address sits inside its /64 rather than at the start of it.
    Address::factory()->for($block)->create([
        'ip' => '2001:db8:0:6::25',
        'server_id' => Server::factory()->for(Node::factory())->for(Storage::factory())->create()->id,
    ]);

    reserveIn($block, ['2001:db8:0:5::/64', '2001:db8:0:6::-2001:db8:0:8::'])
        ->assertSuccessful()
        ->assertJsonPath('data.affected', 3)
        ->assertJsonPath('data.skipped', 1);

    expect(Address::query()->where('address_block_id', $block->id)->where('state_reason', AddressStateReason::Admin)->orderBy('ip')->pluck('ip')->all())
        ->toBe(['2001:db8:0:5::', '2001:db8:0:7::', '2001:db8:0:8::']);
});

it('hands out /64s from an on-demand block, around the reserved ones', function (): void {
    $block = onDemandBlock($this->group, ['prefix_length_from' => 40, 'prefix_length_to' => 64]);
    $interface = NetworkInterface::create(['node_id' => Node::factory()->create()->id, 'name' => 'vmbr0']);
    $this->group->networkInterfaces()->attach($interface);

    reserveIn($block, ['2001:db8:0:2::'])->assertSuccessful();

    // The gateway is in the first /64.
    $handedOut = DB::transaction(fn () => app(AddressAllocationService::class)->handle($interface->id, 0, 2));
    expect($handedOut->pluck('ip')->all())->toBe(['2001:db8:0:1::', '2001:db8:0:3::']);
});

it('refuses addresses it cannot reserve', function (array $addresses, string $message): void {
    reserveIn(onDemandBlock($this->group), $addresses)
        ->assertUnprocessable()
        ->assertJsonPath('errors.addresses.0', $message);
})->with([
    'not an address' => [['banana'], "banana isn't an address or a range in this block."],
    'outside the block' => [['2001:db9::5'], "2001:db9::5 isn't an address or a range in this block."],
    'a short form' => [['::5'], "::5 isn't an address or a range in this block."],
    'backwards' => [['2001:db8::9-2001:db8::3'], 'That range ends before it starts.'],
    'too many' => [['2001:db8::-2001:db8::ffff'], 'You can select up to 4,096 addresses at a time.'],
    'too many across entries' => [['2001:db8::-2001:db8::fff', '2001:db8::1000'], 'You can select up to 4,096 addresses at a time.'],
    'not text' => [[['2001:db8::5']], 'Each address must be text.'],
]);

it('refuses when none of the addresses are free', function (): void {
    reserveIn(onDemandBlock($this->group), ['2001:db8::1'])
        ->assertConflict()
        ->assertJsonPath('code', 'address_not_available');

    expect(Address::query()->count())->toBe(0);
});
