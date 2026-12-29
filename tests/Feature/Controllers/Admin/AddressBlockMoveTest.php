<?php

use App\Enums\Admin\AdminPermission;
use App\Enums\Audit\AuditEvent;
use App\Jobs\Server\BatchSyncNetworkSettingsJob;
use App\Models\Address;
use App\Models\AddressBlock;
use App\Models\AddressBlockGroup;
use App\Models\AuditLog;
use App\Models\NetworkInterface;
use App\Models\Node;
use App\Models\Server;
use Illuminate\Support\Facades\Bus;

beforeEach(function (): void {
    Bus::fake([BatchSyncNetworkSettingsJob::class]);

    $this->node = Node::factory()->create();
    $this->bridge = NetworkInterface::factory()->create(['node_id' => $this->node->id, 'name' => 'vmbr0']);
    $this->source = AddressBlockGroup::factory()->create(['name' => 'Public']);
    $this->target = AddressBlockGroup::factory()->create(['name' => 'Spare']);
    $this->block = AddressBlock::factory()->for($this->source)->create([
        'base_ip' => '192.0.2.0',
        'gateway' => '192.0.2.1',
        'prefix_length_from' => 24,
        'prefix_length_to' => 32,
    ]);
});

function moveBlock(AddressBlock $block, AddressBlockGroup $target, $as = null)
{
    return test()->actingAs($as ?? admin())->postJson(
        "/api/admin/address-block-groups/{$block->address_block_group_id}/address-blocks/{$block->id}/move",
        ['address_block_group_id' => $target->id],
    );
}

/** A server on $bridge holding one of the block's addresses. */
function serverInBlock(AddressBlock $block, ?NetworkInterface $bridge, Node $node, array $attributes = []): Server
{
    $server = Server::factory()->create([
        'node_id' => $node->id,
        'network_interface_id' => $bridge?->id,
        ...$attributes,
    ]);
    Address::factory()->for($block)->create(['server_id' => $server->id]);

    return $server;
}

it('moves a block and its addresses to another pool', function (): void {
    $address = Address::factory()->for($this->block)->create();

    moveBlock($this->block, $this->target)
        ->assertOk()
        ->assertJsonPath('data.address_block_group_id', $this->target->id);

    expect($this->block->fresh()->address_block_group_id)->toBe($this->target->id)
        ->and($address->fresh()->address_block_id)->toBe($this->block->id)
        ->and(AuditLog::query()->forEvent(AuditEvent::ADMIN_ADDRESS_BLOCK_MOVED)->sole()->properties)
        ->toMatchArray(['from' => 'Public', 'to' => 'Spare']);

    Bus::assertDispatched(BatchSyncNetworkSettingsJob::class, fn ($job) => $job->addressBlock->is($this->block));
});

it('moves a block in use when the target pool reaches its servers', function (): void {
    $this->bridge->addressBlockGroups()->attach([$this->source->id, $this->target->id]);
    $server = serverInBlock($this->block, $this->bridge, $this->node);

    moveBlock($this->block, $this->target)->assertOk();

    expect($server->addresses()->sole()->addressBlock->address_block_group_id)->toBe($this->target->id);
});

it('refuses a move that leaves a server without a path to its addresses', function (): void {
    $this->bridge->addressBlockGroups()->attach($this->source->id);
    // On the node, but another bridge than the server's.
    NetworkInterface::factory()->create(['node_id' => $this->node->id, 'name' => 'vmbr1'])
        ->addressBlockGroups()->attach($this->target->id);
    serverInBlock($this->block, $this->bridge, $this->node, ['name' => 'web-1']);

    moveBlock($this->block, $this->target)
        ->assertUnprocessable()
        ->assertJsonValidationErrors([
            'address_block_group_id' => 'web-1 uses addresses from this block, and Spare isn’t attached to its network. Attach Spare to it first.',
        ]);

    expect($this->block->fresh()->address_block_group_id)->toBe($this->source->id);
    Bus::assertNotDispatched(BatchSyncNetworkSettingsJob::class);
});

it('refuses a move to a pool kept to another VLAN on the server\'s bridge', function (): void {
    $this->bridge->update(['is_vlan_aware' => true]);
    $this->bridge->addressBlockGroups()->attach($this->source->id);
    $this->bridge->addressBlockGroups()->attach($this->target->id, ['vlan_tag' => 20]);
    serverInBlock($this->block, $this->bridge, $this->node, ['vlan_tag' => 10]);

    moveBlock($this->block, $this->target)->assertJsonValidationErrorFor('address_block_group_id');
});

it('checks the node of a server with no bridge on record', function (): void {
    $this->bridge->addressBlockGroups()->attach($this->source->id);
    serverInBlock($this->block, null, $this->node);

    moveBlock($this->block, $this->target)->assertJsonValidationErrorFor('address_block_group_id');

    $this->bridge->addressBlockGroups()->attach($this->target->id);

    moveBlock($this->block, $this->target)->assertOk();
});

it('names a few stranded servers and counts the rest', function (): void {
    foreach (['a', 'b', 'c', 'd', 'e'] as $name) {
        serverInBlock($this->block, $this->bridge, $this->node, ['name' => $name]);
    }

    $message = moveBlock($this->block, $this->target)->json('errors.address_block_group_id.0');

    expect($message)->toStartWith('a, b, c and 2 more use addresses from this block')
        ->toContain('their networks');
});

it('refuses a move to the pool the block is already in', function (): void {
    moveBlock($this->block, $this->source)->assertJsonValidationErrorFor('address_block_group_id');
});

it('refuses to move a NAT network\'s block or move a block into one', function (): void {
    $nat = NetworkInterface::factory()->create(['node_id' => $this->node->id, 'name' => 'natnet']);
    $natPool = AddressBlockGroup::factory()->create(['nat_network_id' => $nat->id]);
    $natBlock = AddressBlock::factory()->for($natPool)->create([
        'base_ip' => '10.10.0.0',
        'gateway' => '10.10.0.1',
        'prefix_length_from' => 24,
        'prefix_length_to' => 32,
    ]);

    moveBlock($natBlock, $this->target)->assertJsonValidationErrorFor('address_block_group_id');
    moveBlock($this->block, $natPool)->assertJsonValidationErrorFor('address_block_group_id');

    expect($natBlock->fresh()->address_block_group_id)->toBe($natPool->id)
        ->and($this->block->fresh()->address_block_group_id)->toBe($this->source->id);
});

it('needs a target pool that exists', function (): void {
    $this->actingAs(admin())
        ->postJson("/api/admin/address-block-groups/{$this->source->id}/address-blocks/{$this->block->id}/move", [
            'address_block_group_id' => 999999,
        ])
        ->assertJsonValidationErrorFor('address_block_group_id');
});

it('needs permission to manage pools', function (): void {
    moveBlock($this->block, $this->target, operator([AdminPermission::ADDRESS_BLOCK_GROUPS_READ]))->assertForbidden();
    moveBlock($this->block, $this->target, operator([AdminPermission::ADDRESS_BLOCK_GROUPS_MANAGE]))->assertOk();
});
