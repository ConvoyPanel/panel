<?php

use App\Enums\Server\ServerFlagReason;
use App\Models\Node;
use App\Models\Server;

it("lists the servers whose VM isn't on the node anymore", function (): void {
    $node = Node::factory()->create();
    $gone = Server::factory()->create(['node_id' => $node->id, 'vmid' => 122, 'name' => 'web']);
    $gone->raiseFlag(ServerFlagReason::GUEST_MISSING, ['vmid' => 122, 'node' => $node->name]);

    Server::factory()->create(['node_id' => $node->id, 'vmid' => 123]);
    Server::factory()->create(['node_id' => Node::factory()->create()->id, 'vmid' => 124])
        ->raiseFlag(ServerFlagReason::GUEST_MISSING, ['vmid' => 124, 'node' => 'other']);

    $this->actingAs(admin())
        ->getJson("/api/admin/nodes/{$node->id}/guests")
        ->assertOk()
        ->assertJsonPath('data.missing', [['server_id' => $gone->id, 'server_name' => 'web', 'vmid' => 122]]);

    $this->getJson('/api/admin/overview')
        ->assertOk()
        ->assertJsonPath('data.servers.missing_guests', 2);
});
