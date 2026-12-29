<?php

use App\Models\AddressBlockGroup;
use App\Models\NetworkInterface;
use App\Models\Node;
use App\Models\Server;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/*
 * Lists that show a node on every row. Each row has a node of its own here, so
 * what a row loads for itself is an error.
 */

beforeEach(function (): void {
    $this->admin = User::factory()->create(['is_root_admin' => true]);
    $this->pool = AddressBlockGroup::factory()->create();
    $this->servers = collect(range(1, 3))->map(function () {
        $node = Node::factory()->create();
        NetworkInterface::factory()->for($node)->create()->addressBlockGroups()->attach($this->pool);

        return Server::factory()->for($node)->for($this->admin)->create(['memory' => 512 * 1048576]);
    });

    Model::preventLazyLoading();
});

afterEach(fn () => Model::preventLazyLoading(false));

it('loads the nodes of a list together', function (string $url): void {
    $this->actingAs($this->admin)
        ->getJson(str_replace('{pool}', $this->pool->id, $url))
        ->assertOk()
        ->assertJsonCount(3, 'data');
})->with([
    'a customer\'s servers' => '/api/client/v1/servers',
    'the servers a pool can serve' => '/api/admin/address-block-groups/{pool}/compatible-servers',
    'the nodes of a pool' => '/api/admin/address-block-groups/{pool}/nodes',
]);

it('gives the figures of a pool\'s nodes', function (): void {
    $this->actingAs($this->admin)
        ->getJson("/api/admin/address-block-groups/{$this->pool->id}/nodes")
        ->assertJsonPath('data.0.node.memory_allocated', 512 * 1048576)
        ->assertJsonPath('data.0.node.servers_count', 1);
});
