<?php

use App\Models\Address;
use App\Models\AddressBlock;
use App\Models\AddressBlockGroup;

function repairMigratedBlocks(): void
{
    (require database_path('migrations/2026_12_19_000001_hand_out_single_addresses_from_migrated_blocks.php'))->up();
}

it('makes a migrated block hand out single addresses', function (): void {
    $v4 = AddressBlock::factory()->create([
        'base_ip' => '192.0.2.80',
        'gateway' => '192.0.2.81',
        'prefix_length_from' => 29,
        'prefix_length_to' => 29,
    ]);
    $v6 = AddressBlock::factory()->ipv6()->create([
        'base_ip' => '2001:db8::',
        'gateway' => null,
        'prefix_length_from' => 64,
        'prefix_length_to' => 64,
    ]);
    // One /29 handed out whole: its only row is at the base IP.
    $whole = AddressBlock::factory()->create([
        'base_ip' => '198.51.100.8',
        'gateway' => null,
        'prefix_length_from' => 29,
        'prefix_length_to' => 29,
    ]);
    $empty = AddressBlock::factory()->create([
        'base_ip' => '203.0.113.0',
        'gateway' => null,
        'prefix_length_from' => 28,
        'prefix_length_to' => 28,
    ]);

    Address::factory()->for($v4)->create(['ip' => '192.0.2.82', 'prefix_length' => 29]);
    Address::factory()->for($v4)->create(['ip' => '192.0.2.85', 'prefix_length' => 29]);
    Address::factory()->for($v6)->create(['ip' => '2001:db8::5', 'prefix_length' => 64]);
    Address::factory()->for($whole)->create(['ip' => '198.51.100.8', 'prefix_length' => 29]);

    repairMigratedBlocks();

    expect($v4->refresh()->prefix_length_to)->toBe(32)
        ->and($v6->refresh()->prefix_length_to)->toBe(128)
        ->and($whole->refresh()->prefix_length_to)->toBe(29)
        ->and($empty->refresh()->prefix_length_to)->toBe(28);
});

it('gives addresses from another subnet a block of their own', function (): void {
    /** @var AddressBlockGroup $group */
    $group = AddressBlockGroup::factory()->create();
    // A 5.x pool with two /24s under one gateway, built as one block for the first.
    $mixed = AddressBlock::factory()->for($group)->create([
        'name' => 'Migrated Block (192.0.2.0/24)',
        'base_ip' => '192.0.2.0',
        'gateway' => '192.0.2.1',
        'mac_address' => '02:00:00:00:00:01',
        'prefix_length_from' => 24,
        'prefix_length_to' => 24,
    ]);
    $home = Address::factory()->for($mixed)->create(['ip' => '192.0.2.10', 'prefix_length' => 24]);
    $away = Address::factory()->for($mixed)->create(['ip' => '198.51.100.10', 'prefix_length' => 24]);
    $awayToo = Address::factory()->for($mixed)->create(['ip' => '198.51.100.11', 'prefix_length' => 24]);

    // Scattered single addresses routed to one upstream, built as one /32 block for the first.
    $singles = AddressBlock::factory()->for($group)->create([
        'base_ip' => '203.0.113.7',
        'gateway' => '203.0.113.1',
        'prefix_length_from' => 32,
        'prefix_length_to' => 32,
    ]);
    Address::factory()->for($singles)->create(['ip' => '203.0.113.7', 'prefix_length' => 32]);
    Address::factory()->for($singles)->create(['ip' => '203.0.113.90', 'prefix_length' => 32]);
    Address::factory()->for($singles)->create(['ip' => '203.0.113.200', 'prefix_length' => 32]);

    repairMigratedBlocks();

    expect($home->refresh()->address_block_id)->toBe($mixed->id)
        ->and($mixed->refresh()->prefix_length_to)->toBe(32);

    $split = AddressBlock::query()->find($away->refresh()->address_block_id);

    expect($awayToo->refresh()->address_block_id)->toBe($split->id)
        ->and($split->only(['address_block_group_id', 'name', 'base_ip', 'gateway', 'mac_address', 'prefix_length_from', 'prefix_length_to']))
        ->toBe([
            'address_block_group_id' => $group->id,
            'name' => 'Migrated Block (198.51.100.0/24)',
            'base_ip' => '198.51.100.0',
            'gateway' => '192.0.2.1',
            'mac_address' => '02:00:00:00:00:01',
            'prefix_length_from' => 24,
            'prefix_length_to' => 32,
        ]);

    $singleBlocks = AddressBlock::query()->where('base_ip', 'like', '203.0.113.%')->orderBy('id')->get();

    expect($singleBlocks->map(fn (AddressBlock $block) => [$block->base_ip, $block->prefix_length_to, $block->addresses()->count()])->all())
        ->toBe([['203.0.113.7', 32, 1], ['203.0.113.90', 32, 1], ['203.0.113.200', 32, 1]]);

    // Every address now sits inside its own block.
    Address::query()->with('addressBlock')->get()
        ->each(fn (Address $address) => expect($address->addressBlock->containsAddress($address->ip))->toBeTrue());
});

it('groups a 5.x pool into one block per subnet on upgrade', function (): void {
    $migration = require database_path('migrations/2025_05_07_194624_ipam_revision.php');
    $row = fn (string $ip, string $prefix, string $gateway) => (object) [
        'address_pool_id' => 1, 'gateway' => $gateway, 'prefix_length' => $prefix,
        'type' => 'ipv4', 'mac_address' => null, 'ip' => $ip, 'id' => 0,
    ];

    $groups = $migration->groupIntoBlocks(collect([
        $row('192.0.2.10', '24', '192.0.2.1'),
        $row('192.0.2.11', '24', '192.0.2.1'),
        $row('198.51.100.10', '24', '192.0.2.1'),
        $row('203.0.113.7', '32', '203.0.113.1'),
        $row('203.0.113.90', '32', '203.0.113.1'),
    ]), ['address_pool_id', 'gateway', 'prefix_length', 'type', 'mac_address']);

    expect($groups->map(fn ($rows) => $rows->pluck('ip')->all())->values()->all())->toBe([
        ['192.0.2.10', '192.0.2.11'],
        ['198.51.100.10'],
        ['203.0.113.7'],
        ['203.0.113.90'],
    ]);
});
