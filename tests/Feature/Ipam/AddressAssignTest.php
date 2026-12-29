<?php

use App\Enums\Network\AddressState;
use App\Enums\Network\AddressStateReason;
use App\Jobs\Server\SyncNetworkSettingsJob;
use App\Models\Address;
use App\Models\AddressBlock;
use App\Models\AddressBlockGroup;
use App\Models\NetworkInterface;
use App\Models\Node;
use App\Models\Server;
use App\Models\Storage;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

beforeEach(function (): void {
    Queue::fake();

    $node = Node::factory()->create();
    $this->server = Server::factory()->for($node)->for(Storage::factory())->create();
    $this->group = AddressBlockGroup::factory()->create();
    $this->group->networkInterfaces()->attach(NetworkInterface::create(['node_id' => $node->id, 'name' => 'vmbr0']));
    $this->block = AddressBlock::factory()->for($this->group)->create([
        'base_ip' => '2001:db8::', 'gateway' => '2001:db8::1', 'prefix_length_from' => 64, 'prefix_length_to' => 128,
    ]);
});

function assignAddress(string $ip, Server $server): TestResponse
{
    $block = test()->block;

    return test()->actingAs(admin())->postJson(
        "/api/admin/address-block-groups/{$block->address_block_group_id}/address-blocks/{$block->id}/addresses/assign",
        ['address' => $ip, 'server_id' => $server->id],
    );
}

it('gives a server an address that has no row yet', function (): void {
    assignAddress('2001:db8::50', $this->server)
        ->assertSuccessful()
        ->assertJsonPath('data.ip', '2001:db8::50')
        ->assertJsonPath('data.state', 'assigned')
        ->assertJsonPath('data.server_id', $this->server->id)
        ->assertJsonPath('data.prefix_length', 64);

    Queue::assertPushed(SyncNetworkSettingsJob::class, 1);
});

it('refuses an address that is taken', function (array $row, string $message): void {
    Address::factory()->for($this->block)->create(['ip' => '2001:db8::50', ...value($row['with'] ?? fn () => $row)]);

    assignAddress('2001:db8::50', $this->server)
        ->assertUnprocessable()
        ->assertJsonPath('errors.address.0', $message);

    Queue::assertNothingPushed();
})->with([
    'reserved' => [['state' => AddressState::Reserved, 'state_reason' => AddressStateReason::Admin], '2001:db8::50 is reserved.'],
    'in use' => [['with' => fn () => ['server_id' => Server::factory()->for(Node::factory())->for(Storage::factory())->create()->id]], '2001:db8::50 is in use by another server.'],
]);

it('leaves no row behind when the server cannot reach the pool', function (): void {
    $elsewhere = Server::factory()->for(Node::factory())->for(Storage::factory())->create();

    assignAddress('2001:db8::50', $elsewhere)->assertUnprocessable()->assertJsonValidationErrors('server_id');

    expect(Address::query()->where('ip', '2001:db8::50')->exists())->toBeFalse();
});
