<?php

use App\Models\Address;
use App\Models\AddressBlock;

it('gives addresses stored at /32 or /128 their block\'s prefix', function (): void {
    $v4 = AddressBlock::factory()->create([
        'base_ip' => '10.10.0.0',
        'gateway' => '10.10.0.1',
        'prefix_length_from' => 24,
        'prefix_length_to' => 32,
    ]);
    $v6 = AddressBlock::factory()->ipv6()->create([
        'base_ip' => '2001:db8::',
        'gateway' => null,
        'prefix_length_from' => 64,
        'prefix_length_to' => 128,
    ]);
    $delegating = AddressBlock::factory()->create([
        'base_ip' => '198.51.100.0',
        'gateway' => null,
        'prefix_length_from' => 24,
        'prefix_length_to' => 29,
    ]);

    $generated = Address::factory()->for($v4)->create(['ip' => '10.10.0.2', 'prefix_length' => 32]);
    $imported = Address::factory()->for($v4)->create(['ip' => '10.10.0.3', 'prefix_length' => 25]);
    $v6Generated = Address::factory()->for($v6)->create(['ip' => '2001:db8::2', 'prefix_length' => 128]);
    $unit = Address::factory()->for($delegating)->create(['ip' => '198.51.100.8', 'prefix_length' => 29]);

    (require database_path('migrations/2026_12_17_000011_give_single_addresses_their_segment_prefix.php'))->up();

    expect((int) $generated->refresh()->prefix_length)->toBe(24)
        ->and((int) $v6Generated->refresh()->prefix_length)->toBe(64)
        // Left alone: what the guest had, and a delegated unit's own prefix.
        ->and((int) $imported->refresh()->prefix_length)->toBe(25)
        ->and((int) $unit->refresh()->prefix_length)->toBe(29);
});
