<?php

use App\Enums\Node\NodeStatus;
use App\Models\Node;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

beforeEach(function (): void {
    $this->actingAs(User::factory()->create(['is_root_admin' => true]));
    [$this->down, $this->up] = collect(['down', 'up'])->map(function (string $name) {
        $node = Node::factory()->create(['status' => NodeStatus::ONLINE]);
        $node->forceFill([
            'agent_uuid' => (string) Str::uuid(),
            'agent_secret' => str_repeat('k', 32),
            'agent_public_url' => "https://{$name}.example.com",
            'agent_enrolled_at' => now(),
        ])->save();

        return $node;
    })->all();
});

it('takes the settings for an image from any node that answers', function (): void {
    Http::fake([
        'down.example.com/*' => Http::response(null, 502),
        'up.example.com/*' => Http::response(['parameters' => ['bios' => ['type' => 'string']]]),
    ]);

    $this->getJson('/api/admin/images/schema')
        ->assertOk()
        ->assertJsonPath('data.node_id', $this->up->id)
        ->assertJsonPath('data.parameters', ['bios' => ['type' => 'string']]);
});

it('says it uses its own copy when no node answers, and asks again soon', function (): void {
    $status = 502;
    Http::fake(function () use (&$status) {
        return Http::response(['parameters' => ['bios' => ['type' => 'string']]], $status);
    });

    $this->getJson('/api/admin/images/schema')->assertOk()->assertJsonPath('data.node_id', null);
    $this->getJson("/api/admin/images/schema?node_id={$this->up->id}")->assertJsonPath('data.node_id', null);

    // The panel's own copy used to be kept for a day as if it was the node's.
    $status = 200;
    $this->travel(6)->minutes();
    $this->getJson("/api/admin/images/schema?node_id={$this->up->id}")->assertJsonPath('data.node_id', $this->up->id);
});
