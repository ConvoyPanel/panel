<?php

use App\Models\AddressBlock;
use Illuminate\Support\Facades\DB;

function macaddrMigration(): object
{
    return require database_path('migrations/2026_12_11_000001_store_mac_addresses_as_macaddr.php');
}

it('converts each stored MAC, however it was typed, to a macaddr', function (): void {
    $migration = macaddrMigration();
    $blocks = AddressBlock::factory()->count(4)->create();

    $migration->down();
    foreach (['bc:24:11:87:bf:59', 'BC-24-11-87-BF-5A', 'bc24.1187.bf5b', ''] as $i => $mac) {
        DB::table('address_blocks')->where('id', $blocks[$i]->id)->update(['mac_address' => $mac]);
    }

    $migration->up();

    expect($blocks->map(fn (AddressBlock $block) => $block->fresh()->mac_address)->all())
        ->toBe(['BC:24:11:87:BF:59', 'BC:24:11:87:BF:5A', 'BC:24:11:87:BF:5B', null]);
});

it('stops, naming the block, rather than drop a MAC that isn\'t one', function (): void {
    $migration = macaddrMigration();
    $block = AddressBlock::factory()->create(['name' => 'Legacy']);

    $migration->down();
    DB::table('address_blocks')->where('id', $block->id)->update(['mac_address' => 'not-a-mac']);

    expect(fn () => $migration->up())
        ->toThrow(RuntimeException::class, "block {$block->id} (Legacy) has \"not-a-mac\"");

    expect(DB::table('address_blocks')->where('id', $block->id)->value('mac_address'))->toBe('not-a-mac');
});
