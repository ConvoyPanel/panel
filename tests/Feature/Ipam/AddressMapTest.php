<?php

use App\Actions\Ipam\GenerateAddressesAction;
use App\Enums\Network\AddressState;
use App\Models\Address;
use App\Models\AddressBlock;
use App\Models\AddressBlockGroup;
use App\Models\Node;
use App\Models\Server;
use App\Models\Storage;
use App\Models\User;
use Illuminate\Testing\TestResponse;

beforeEach(function (): void {
    $this->admin = User::factory()->create(['is_root_admin' => true]);
    $this->group = AddressBlockGroup::factory()->create();
});

function addressMapUrl(AddressBlock $block): string
{
    return "/api/admin/address-block-groups/{$block->address_block_group_id}"
        ."/address-blocks/{$block->id}/addresses/map";
}

function mapTestBlock(AddressBlockGroup $group, array $attributes = []): AddressBlock
{
    return AddressBlock::factory()->for($group)->create(array_merge([
        'base_ip' => '192.0.2.0',
        'gateway' => '192.0.2.1',
        'prefix_length_from' => 24,
        'prefix_length_to' => 32,
    ], $attributes));
}

it('returns one cell per unit, in address order', function (): void {
    $block = mapTestBlock($this->group);
    app(GenerateAddressesAction::class)->execute($block);

    $map = $this->actingAs($this->admin)
        ->getJson(addressMapUrl($block))
        ->assertSuccessful()
        ->json('data');

    expect($map['window'])->toBeNull()
        ->and($map['match'])->toBeNull()
        ->and($map['next_free'])->toBe('192.0.2.2')
        ->and($map['units'])->toHaveCount(256);

    // .0 network, .1 gateway and .255 broadcast are the panel's own, and they sit exactly where
    // the subnet puts them rather than wherever the rows happened to be written.
    expect($map['units'][0]['state'])->toBe('system')
        ->and($map['units'][0]['ip'])->toBe('192.0.2.0')
        ->and($map['units'][1]['state'])->toBe('system')
        ->and($map['units'][255]['state'])->toBe('system')
        ->and($map['units'][255]['ip'])->toBe('192.0.2.255')
        ->and($map['units'][100]['state'])->toBe('available')
        ->and($map['units'][100]['ip'])->toBe('192.0.2.100');
});

it('places an address by its address, not by its row order', function (): void {
    $block = mapTestBlock($this->group);

    // Written out of order on purpose: a map built from row order would put .200 at index 0.
    Address::factory()->for($block)->create(['ip' => '192.0.2.200', 'state' => AddressState::Available]);
    Address::factory()->for($block)->create(['ip' => '192.0.2.5', 'state' => AddressState::Reserved]);

    $map = $this->actingAs($this->admin)
        ->getJson(addressMapUrl($block))
        ->assertSuccessful()
        ->json('data');

    expect($map['units'][200]['ip'])->toBe('192.0.2.200')
        ->and($map['units'][200]['state'])->toBe('available')
        ->and($map['units'][5]['ip'])->toBe('192.0.2.5')
        ->and($map['units'][5]['state'])->toBe('reserved')
        // Everything else is a real unit with no record behind it yet — it still knows its own
        // address, because a cell labeled only by its offset tells an operator nothing.
        ->and($map['units'][0]['state'])->toBe('ungenerated')
        ->and($map['units'][0]['ip'])->toBe('192.0.2.0')
        ->and($map['units'][0]['address_id'])->toBeNull()
        ->and($map['units'][32]['ip'])->toBe('192.0.2.32')
        ->and($map['units'][32]['address_id'])->toBeNull();
});

it('names the server on an assigned cell', function (): void {
    $block = mapTestBlock($this->group);
    $server = Server::factory()
        ->for(Node::factory())
        ->for(Storage::factory())
        ->create(['name' => 'web-fra-01']);

    Address::factory()->for($block)->create([
        'ip' => '192.0.2.42',
        'server_id' => $server->id,
    ]);

    $unit = $this->actingAs($this->admin)
        ->getJson(addressMapUrl($block))
        ->assertSuccessful()
        ->json('data.units.42');

    expect($unit['state'])->toBe('assigned')
        ->and($unit['server_name'])->toBe('web-fra-01');
});

/** A /64 of single IPv6 addresses, which has no rows until something takes one. */
function onDemandMapBlock(AddressBlockGroup $group, array $attributes = []): AddressBlock
{
    return mapTestBlock($group, [
        'base_ip' => '2001:db8::',
        'gateway' => '2001:db8::1',
        'prefix_length_from' => 64,
        'prefix_length_to' => 128,
        ...$attributes,
    ]);
}

function readMap(AddressBlock $block, array $query = []): TestResponse
{
    return test()->actingAs(test()->admin)->getJson(addressMapUrl($block).'?'.http_build_query($query));
}

it('draws an on-demand block a part at a time, with addresses that have no row as free', function (): void {
    $block = onDemandMapBlock($this->group);

    $map = readMap($block)->assertSuccessful()->json('data');

    expect($map['units'])->toHaveCount(256)
        ->and($map['units'][0])->toMatchArray(['ip' => '2001:db8::', 'state' => 'system', 'address_id' => null])
        ->and($map['units'][1]['state'])->toBe('system')
        ->and($map['units'][2])->toMatchArray(['ip' => '2001:db8::2', 'state' => 'available', 'address_id' => null])
        ->and($map['units'][255]['ip'])->toBe('2001:db8::ff')
        ->and($map['window'])->toBe(['previous' => null, 'next' => '2001:db8::100', 'in_use' => []])
        ->and($map['next_free'])->toBe('2001:db8::2')
        // Looking at the map writes nothing.
        ->and(Address::query()->count())->toBe(0);
});

it('moves through a large block', function (): void {
    $block = onDemandMapBlock($this->group);
    Address::factory()->for($block)->create(['ip' => '2001:db8::2', 'state' => AddressState::Reserved]);
    Address::factory()->for($block)->create(['ip' => '2001:db8::5010', 'state' => AddressState::Reserved, 'note' => 'Routers']);

    $map = readMap($block, ['at' => '2001:db8::50ab'])->assertSuccessful()->json('data');

    expect($map['units'][0]['ip'])->toBe('2001:db8::5000')
        ->and($map['units'][16])->toMatchArray(['ip' => '2001:db8::5010', 'state' => 'reserved', 'note' => 'Routers'])
        ->and($map['window'])->toBe([
            'previous' => '2001:db8::4f00',
            'next' => '2001:db8::5100',
            'in_use' => ['2001:db8::', '2001:db8::5000'],
        ])
        ->and($map['next_free'])->toBe('2001:db8::3');

    expect(readMap($block, ['at' => '2001:db8::ffff:ffff:ffff:ffff'])->json('data.window.next'))->toBeNull();
    readMap($block, ['at' => '2001:db9::'])->assertJsonValidationErrors('at');
});

it('draws a block that hands out /64s', function (int $from): void {
    $block = onDemandMapBlock($this->group, ['prefix_length_from' => $from, 'prefix_length_to' => 64]);
    Address::factory()->for($block)->create(['ip' => '2001:db8:0:5::', 'state' => AddressState::Reserved]);

    $map = readMap($block, ['find' => '102'])->assertSuccessful()->json('data');

    expect($map['match'][0]['ip'])->toBe('2001:db8:0:102::')
        ->and($map['units'][0]['ip'])->toBe('2001:db8:0:100::')
        ->and($map['units'])->toHaveCount(256)
        ->and($map['window']['previous'])->toBe('2001:db8::')
        ->and($map['window']['in_use'])->toBe(['2001:db8::'])
        ->and($map['next_free'])->toBe('2001:db8:0:1::');
})->with(['generated ahead of time' => 48, 'on demand' => 40]);

it('draws a /16 a part at a time', function (): void {
    $block = mapTestBlock($this->group, ['base_ip' => '10.0.0.0', 'gateway' => null, 'prefix_length_from' => 16]);

    $map = readMap($block, ['at' => '10.0.3.7'])->assertSuccessful()->json('data');

    expect($map['units'])->toHaveCount(256)
        ->and($map['units'][0])->toMatchArray(['ip' => '10.0.3.0', 'state' => 'ungenerated'])
        ->and($map['window']['next'])->toBe('10.0.4.0');
});

it('finds addresses by address, range, server and note', function (string $find, array $expected): void {
    $block = onDemandMapBlock($this->group);
    $server = Server::factory()->for(Node::factory())->for(Storage::factory())->create(['name' => 'db1']);
    Address::factory()->for($block)->create(['ip' => '2001:db8::5', 'server_id' => $server->id]);
    foreach (['2001:db8::7000', '2001:db8::7001'] as $ip) {
        Address::factory()->for($block)->create(['ip' => $ip, 'state' => AddressState::Reserved, 'note' => 'Acme Corp']);
    }

    $map = readMap($block, ['find' => $find])->assertSuccessful()->json('data');

    expect(array_column($map['match'], 'ip'))->toBe($expected)
        // The part that holds the first of them.
        ->and(array_column($map['units'], 'ip'))->toContain($expected[0]);
})->with([
    'an address' => ['2001:db8::9000', ['2001:db8::9000']],
    'its end' => ['::9000', ['2001:db8::9000']],
    'its digits' => ['9000', ['2001:db8::9000']],
    'a range' => ['::9000-::9002', ['2001:db8::9000', '2001:db8::9001', '2001:db8::9002']],
    'a server before an address spelled the same' => ['DB1', ['2001:db8::5']],
    'every address with a note' => ['acme corp', ['2001:db8::7000', '2001:db8::7001']],
    'part of a note' => ['acme', ['2001:db8::7000', '2001:db8::7001']],
]);

it('finds an IPv4 address by its last octets', function (): void {
    $block = mapTestBlock($this->group);

    expect(array_column(readMap($block, ['find' => '.50'])->json('data.match'), 'ip'))->toBe(['192.0.2.50'])
        ->and(array_column(readMap($block, ['find' => '50-52'])->json('data.match'), 'ip'))->toBe(['192.0.2.50', '192.0.2.51', '192.0.2.52']);
});

it('says why a search found nothing', function (string $find, string $message): void {
    readMap(onDemandMapBlock($this->group), ['find' => $find])
        ->assertUnprocessable()
        ->assertJsonPath('errors.find.0', $message);
})->with([
    'no match' => ['zzz', 'Nothing in this block matches "zzz".'],
    'a wildcard' => ['%', 'Nothing in this block matches "%".'],
    'another block' => ['2001:db9::5', 'Nothing in this block matches "2001:db9::5".'],
    'too many' => ['::-::ffff', 'You can select up to 4,096 addresses at a time.'],
]);

it('draws a block that delegates sub-blocks, one cell per delegated prefix', function (): void {
    // A /24 handed out as /28s is 16 units, each a routed prefix rather than one address.
    $block = mapTestBlock($this->group, [
        'gateway' => null,
        'prefix_length_from' => 24,
        'prefix_length_to' => 28,
    ]);
    app(GenerateAddressesAction::class)->execute($block);

    $map = $this->actingAs($this->admin)
        ->getJson(addressMapUrl($block))
        ->assertSuccessful()
        ->json('data');

    expect($map['units'])->toHaveCount(16)
        ->and($map['units'][0]['ip'])->toBe('192.0.2.0')
        ->and($map['units'][1]['ip'])->toBe('192.0.2.16')
        ->and($map['units'][15]['ip'])->toBe('192.0.2.240');
});

it('gives an ungenerated sub-block its own prefix, not the parent\'s', function (): void {
    // /24 handed out as /28s: nothing generated, so every cell is a bare unit — and each one still
    // has to report the address of the prefix it stands for.
    $block = mapTestBlock($this->group, [
        'gateway' => null,
        'prefix_length_from' => 24,
        'prefix_length_to' => 28,
    ]);

    $units = $this->actingAs($this->admin)
        ->getJson(addressMapUrl($block))
        ->assertSuccessful()
        ->json('data.units');

    expect($units)->toHaveCount(16)
        ->and(collect($units)->pluck('state')->unique()->all())->toBe(['ungenerated'])
        ->and($units[0]['ip'])->toBe('192.0.2.0')
        ->and($units[1]['ip'])->toBe('192.0.2.16')
        ->and($units[15]['ip'])->toBe('192.0.2.240');
});

it('addresses an ungenerated v6 unit without overflowing an int', function (): void {
    $block = mapTestBlock($this->group, [
        'base_ip' => '2001:db8::',
        'gateway' => null,
        'prefix_length_from' => 120,
        'prefix_length_to' => 128,
    ]);

    $units = $this->actingAs($this->admin)
        ->getJson(addressMapUrl($block))
        ->assertSuccessful()
        ->json('data.units');

    expect($units)->toHaveCount(256)
        ->and($units[0]['ip'])->toBe('2001:db8::')
        ->and($units[255]['ip'])->toBe('2001:db8::ff');
});
