<?php

use App\Models\NetworkInterface;
use App\Models\Node;
use App\Models\Server;
use App\Models\Storage;
use App\Models\User;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    Http::fake([
        '*/api2/json/cluster/nextid*' => Http::response(['data' => 12345]),
        '*/api2/json/nodes/*/storage' => Http::response(['data' => []]),
    ]);

    $this->node = Node::factory()->create(['memory' => 8 * 1024 ** 3, 'memory_overallocate' => 0]);
    $interface = NetworkInterface::factory()->for($this->node)->create();
    $this->storage = Storage::factory()->create();
    $this->node->storages()->attach($this->storage);

    $this->create = fn (array $body = [], array $limits = []) => $this->actingAs(admin())->postJson('/api/admin/servers', [
        'user_id' => User::factory()->create()->id,
        'node_id' => $this->node->id,
        'storage_id' => $this->storage->id,
        'vmid' => 12345,
        'hostname' => 'test-host',
        'name' => 'Test server',
        'deferred_os_selection' => true,
        'should_start_on_completion' => false,
        'limits' => [
            'network_interface_id' => $interface->id,
            'cpu' => 2,
            'memory' => 4 * 1024 ** 3,
            'disk' => 20 * 1024 ** 3,
            'bandwidth' => -1,
            'addresses_ipv4_count' => 0,
            'addresses_ipv6_count' => 0,
            'backups' => ['count' => -1, 'size' => -1],
            ...$limits,
        ],
        ...$body,
    ]);
});

it('counts the memory the node\'s servers already have', function (): void {
    Server::factory()->create(['node_id' => $this->node->id, 'memory' => 6 * 1024 ** 3]);

    ($this->create)()->assertJsonValidationErrors([
        'limits.memory' => 'The node has handed out all the memory its overallocation allows.',
    ]);

    // 50% more to hand out: 12 GiB, and 6 + 4 fit.
    $this->node->update(['memory_overallocate' => 50]);
    ($this->create)()->assertCreated();
});

it('will not build on a storage of another node', function (): void {
    $elsewhere = Storage::factory()->create();

    ($this->create)(['storage_id' => $elsewhere->id])->assertJsonValidationErrors('storage_id');
    ($this->create)([], ['disks' => [['storage_id' => $elsewhere->id, 'size' => 1024 ** 3]]])
        ->assertJsonValidationErrors('limits.disks.0.storage_id');
});
