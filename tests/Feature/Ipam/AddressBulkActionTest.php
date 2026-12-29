<?php

use App\Enums\Network\AddressState;
use App\Models\Address;
use App\Models\AddressBlock;
use App\Models\AddressBlockGroup;
use App\Models\Node;
use App\Models\Server;
use App\Models\Storage;
use App\Models\User;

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

function bulkUrl(AddressBlock $block): string
{
    return "/api/admin/address-block-groups/{$block->address_block_group_id}"
        ."/address-blocks/{$block->id}/addresses/bulk";
}

it('never releases a system reservation', function (): void {
    $system = Address::factory()->for($this->block)->systemReserved()->create(['ip' => '192.0.2.0']);
    $held = Address::factory()->for($this->block)->create([
        'ip' => '192.0.2.30',
        'state' => AddressState::Reserved,
    ]);

    $result = $this->actingAs($this->admin)
        ->postJson(bulkUrl($this->block), [
            'action' => 'release',
            'ids' => [$system->id, $held->id],
        ])
        ->assertSuccessful()
        ->json('data');

    expect($result['affected'])->toBe(1)
        ->and($result['skipped'])->toBe(1)
        ->and($held->refresh()->state)->toBe(AddressState::Available)
        ->and($system->refresh()->state)->toBe(AddressState::Reserved);
});

it('never deletes a system reservation', function (): void {
    $system = Address::factory()->for($this->block)->systemReserved()->create(['ip' => '192.0.2.0']);
    $free = Address::factory()->for($this->block)->create(['ip' => '192.0.2.30']);

    $this->actingAs($this->admin)
        ->postJson(bulkUrl($this->block), ['action' => 'delete', 'ids' => [$system->id, $free->id]])
        ->assertJsonPath('data.affected', 1)
        ->assertJsonPath('data.skipped', 1);
    $this->deleteJson(str_replace('/bulk', "/{$system->id}", bulkUrl($this->block)))
        ->assertConflict()
        ->assertJsonPath('code', 'address_reserved_by_system');

    expect($system->fresh())->not->toBeNull()
        ->and($free->fresh())->toBeNull();
});

it('leaves an assigned address alone when deleting a selection', function (): void {
    $server = Server::factory()
        ->for(Node::factory())
        ->for(Storage::factory())
        ->create();

    $free = Address::factory()->for($this->block)->create(['ip' => '192.0.2.40']);
    $assigned = Address::factory()->for($this->block)->create([
        'ip' => '192.0.2.41',
        'server_id' => $server->id,
    ]);

    $result = $this->actingAs($this->admin)
        ->postJson(bulkUrl($this->block), [
            'action' => 'delete',
            'ids' => [$free->id, $assigned->id],
        ])
        ->assertSuccessful()
        ->json('data');

    expect($result['affected'])->toBe(1)
        ->and($result['skipped'])->toBe(1)
        ->and(Address::find($free->id))->toBeNull()
        ->and(Address::find($assigned->id))->not->toBeNull();
});

it('will not touch an address from another block named in the body', function (): void {
    $otherBlock = AddressBlock::factory()->for($this->group)->create([
        'base_ip' => '198.51.100.0',
        'gateway' => null,
        'prefix_length_from' => 24,
        'prefix_length_to' => 32,
    ]);
    $outsider = Address::factory()->for($otherBlock)->create(['ip' => '198.51.100.5']);

    $result = $this->actingAs($this->admin)
        ->postJson(bulkUrl($this->block), [
            'action' => 'delete',
            'ids' => [$outsider->id],
        ])
        ->assertSuccessful()
        ->json('data');

    expect($result['affected'])->toBe(0)
        ->and(Address::find($outsider->id))->not->toBeNull();
});

it('rejects an action it does not know', function (): void {
    $address = Address::factory()->for($this->block)->create(['ip' => '192.0.2.50']);

    $this->actingAs($this->admin)
        ->postJson(bulkUrl($this->block), ['action' => 'vaporise', 'ids' => [$address->id]])
        ->assertStatus(422);
});
