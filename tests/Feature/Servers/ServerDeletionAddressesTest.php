<?php

use App\Enums\Network\AddressState;
use App\Enums\Network\AddressStateReason;
use App\Models\Address;
use App\Models\AddressBlock;

it('frees its addresses when a server is deleted', function (): void {
    [$_, $_, $server] = createServerModel();
    $block = AddressBlock::factory()->create(['base_ip' => '192.0.2.0']);
    $assigned = Address::factory()->for($block)->create([
        'ip' => '192.0.2.10',
        'server_id' => $server->id,
        'state' => AddressState::Assigned,
    ]);
    // Held for a migration that will now never finish.
    $held = Address::factory()->for($block)->create([
        'ip' => '192.0.2.11',
        'server_id' => $server->id,
        'state' => AddressState::Reserved,
        'state_reason' => AddressStateReason::Migration,
    ]);
    $other = Address::factory()->for($block)->create([
        'ip' => '192.0.2.12',
        'server_id' => null,
        'state' => AddressState::Reserved,
        'state_reason' => AddressStateReason::Admin,
    ]);

    $server->delete();

    foreach ([$assigned, $held] as $address) {
        $address->refresh();
        expect($address->server_id)->toBeNull()
            ->and($address->state)->toBe(AddressState::Available)
            ->and($address->state_reason)->toBeNull();
    }
    expect($other->refresh()->state)->toBe(AddressState::Reserved);
});

it('frees the addresses earlier deletions left assigned', function (): void {
    $block = AddressBlock::factory()->create(['base_ip' => '192.0.2.0']);
    $stuck = Address::factory()->for($block)->create([
        'ip' => '192.0.2.10',
        'server_id' => null,
        'state' => AddressState::Assigned,
    ]);
    $reserved = Address::factory()->for($block)->create([
        'ip' => '192.0.2.11',
        'server_id' => null,
        'state' => AddressState::Reserved,
        'state_reason' => AddressStateReason::Admin,
    ]);

    (require __DIR__.'/../../../database/migrations/2026_12_08_000006_free_addresses_left_by_deleted_servers.php')->up();

    expect($stuck->refresh()->state)->toBe(AddressState::Available)
        ->and($reserved->refresh()->state)->toBe(AddressState::Reserved);
});
