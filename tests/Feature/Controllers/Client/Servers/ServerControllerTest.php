<?php

use App\Enums\Node\NodeStatus;
use App\Enums\Server\DeploymentStatus;
use App\Enums\Server\DeploymentType;
use App\Enums\Server\PowerState;
use App\Enums\Server\ServerFlagReason;
use App\Models\Deployment;
use App\Models\ImageDefinition;
use App\Models\ImageGroup;
use App\Models\Node;
use App\Models\Relay;
use App\Models\User;
use App\Services\Api\JWTService;
use App\Services\Nodes\GuestStateCache;
use App\Support\Anchor\AnchorProtocol;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

beforeEach(fn () => Cache::flush());

it('only lists servers the authenticated user owns', function (): void {
    [$owner, $_, $server] = createServerModel();

    $otherUser = User::factory()->create();

    $this->actingAs($otherUser)
        ->getJson('/api/client/v1/servers')
        ->assertOk()
        ->assertJsonCount(0, 'data');

    $this->actingAs($owner)
        ->getJson('/api/client/v1/servers')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.uuid', $server->uuid);
});

it('does not list other users servers for root admins', function (): void {
    // The client area is owner-scoped even for admins; they must not see
    // servers they do not own here (the admin area is for that).
    [$_owner, $_, $_server] = createServerModel();

    $admin = User::factory()->create(['is_root_admin' => true]);

    $this->actingAs($admin)
        ->getJson('/api/client/v1/servers')
        ->assertOk()
        ->assertJsonCount(0, 'data');
});

it('lets a server owner send a power command', function (): void {
    fakeProxmox();

    [$owner, $_, $server] = createServerModel();

    $this->actingAs($owner)
        ->postJson("/api/client/v1/servers/{$server->uuid}/power", ['command' => 'shutdown'])
        ->assertNoContent();

    Http::assertSent(fn ($request) => str_contains($request->url(), '/status/shutdown'));
});

it('writes a live state read back into the guest state cache', function (): void {
    // The server list reads the cache and never PVE, so without this the badge
    // there stays stale for up to a poll interval after a power action. The
    // detail page has just paid for a live read; recording it is free.
    [$owner, $node, $server] = createServerModel();

    app(GuestStateCache::class)->put($node, [$server->vmid => PowerState::STOPPED->value]);
    $this->travel(1)->seconds();

    Http::fake(['*/status/current' => Http::response(['data' => [
        'status' => PowerState::RUNNING->value,
        'uptime' => 120,
        'cpu' => 0.1,
        'maxmem' => 1024,
        'mem' => 512,
    ]], 200)]);

    $this->actingAs($owner)
        ->getJson("/api/client/v1/servers/{$server->uuid}/state")
        ->assertOk()
        ->assertJsonPath('data.power_state', PowerState::RUNNING->value);

    expect(app(GuestStateCache::class)->stateFor($server->fresh()))->toBe(PowerState::RUNNING);

    $this->actingAs($owner)
        ->getJson('/api/client/v1/servers')
        ->assertOk()
        ->assertJsonPath('data.0.power_state', PowerState::RUNNING->value);
});

it('says a server is off while a backup holds it paused', function (): void {
    [$owner, $_, $server] = createServerModel();

    Http::fake(['*/status/current' => Http::response(['data' => [
        'status' => 'running', 'qmpstatus' => 'prelaunch', 'lock' => 'backup',
        'uptime' => 12, 'cpu' => 0, 'maxmem' => 1024, 'mem' => 90,
    ]])]);

    $this->actingAs($owner)
        ->getJson("/api/client/v1/servers/{$server->uuid}/state")
        ->assertOk()
        ->assertJsonPath('data.power_state', PowerState::STOPPED->value)
        ->assertJsonMissingPath('data.is_held_paused');
});

it('says that a server is paused', function (string $qemuStatus): void {
    [$owner, $_, $server] = createServerModel();
    Http::fake(['*/status/current' => Http::response(['data' => serverStateFixture(['qmpstatus' => $qemuStatus])])]);

    $this->actingAs($owner)
        ->getJson("/api/client/v1/servers/{$server->uuid}/state")
        ->assertOk()
        ->assertJsonPath('data.power_state', 'paused')
        ->assertJsonMissingPath('data.is_locked');
    $this->getJson("/api/client/v1/servers/{$server->uuid}")->assertJsonPath('data.power_state', 'paused');
})->with([
    'by a command' => 'paused',
    'because its storage is full' => 'io-error',
    'by its operating system' => 'suspended',
]);

it('returns the guest disk and network counters with the live state', function (): void {
    [$owner, $_, $server] = createServerModel();

    Http::fake(['*/status/current' => Http::response(['data' => [
        'status' => PowerState::RUNNING->value,
        'uptime' => 120,
        'cpu' => 0.1,
        'maxmem' => 1024,
        'mem' => 512,
        'diskread' => 4096,
        'diskwrite' => 2048,
        'netin' => 300,
        'netout' => 600,
    ]], 200)]);

    $this->actingAs($owner)
        ->getJson("/api/client/v1/servers/{$server->uuid}/state")
        ->assertOk()
        ->assertJsonPath('data.disk_read', 4096)
        ->assertJsonPath('data.disk_write', 2048)
        ->assertJsonPath('data.net_in', 300)
        ->assertJsonPath('data.net_out', 600);
});

it('does not let a non-owner send a power command', function (): void {
    fakeProxmox();

    [$_owner, $_, $server] = createServerModel();
    $other = User::factory()->create();

    $this->actingAs($other)
        ->postJson("/api/client/v1/servers/{$server->uuid}/power", ['command' => 'shutdown'])
        ->assertNotFound();

    Http::assertNothingSent();
});

it('can generate noVNC authorization token', function (): void {
    fakeProxmox();
    [$user, $node, $server] = createServerModel();
    $node->update([
        ...Node::factory()->withAgent()->raw(),
        'agent_public_url' => 'https://agent.example.com/anchor',
    ]);
    $node->refresh();

    $response = $this->actingAs($user)->postJson(
        "/api/client/v1/servers/{$server->uuid}/create-console-session", [
            'type' => 'novnc',
        ],
    );

    $response->assertCreated()
        ->assertJsonPath('data.url', 'wss://agent.example.com/anchor/api/v1/console')
        ->assertJsonPath('data.protocol', AnchorProtocol::VERSION)
        ->assertJsonPath('data.type', 'novnc')
        ->assertJson(fn ($json) => $json
            ->whereType('data.password', 'string')
            ->etc());

    $token = app(JWTService::class)->decode($node->agent_secret, $response->json('data.token'));
    $password = $response->json('data.password');
    expect($token->isPermittedFor($node->agent_uuid))->toBeTrue()
        ->and($token->isRelatedTo($user->uuid))->toBeTrue()
        ->and($password)->toHaveLength(8)
        ->and($token->claims()->get('console'))->toBe([
            'type' => 'qemu_vnc',
            'vm_id' => $server->vmid,
            'password' => $password,
        ]);
});

it('nests the agent session inside a relay session', function (): void {
    fakeProxmox();
    [$user, $node, $server] = createServerModel();
    $relay = Relay::factory()->enrolled()->create([
        'public_url' => 'https://relay.example.com',
    ]);
    $node->update([
        ...Node::factory()->withAgent()->raw(),
        'agent_public_url' => 'https://agent.internal.example.com',
        'relay_id' => $relay->id,
    ]);
    $node->refresh();

    $response = $this->actingAs($user)->postJson(
        "/api/client/v1/servers/{$server->uuid}/create-console-session",
        ['type' => 'xtermjs'],
    );

    $response->assertCreated()
        ->assertJsonPath('data.url', 'wss://relay.example.com/api/v1/console')
        ->assertJsonPath('data.password', null);

    $outer = app(JWTService::class)->decode($relay->secret, $response->json('data.token'));
    $relayClaim = $outer->claims()->get('relay');
    expect($relayClaim['url'])->toBe('wss://agent.internal.example.com/api/v1/console');

    $inner = app(JWTService::class)->decode($node->agent_secret, $relayClaim['token']);
    expect($inner->isPermittedFor($node->agent_uuid))->toBeTrue()
        ->and($inner->claims()->get('console')['type'])->toBe('qemu_terminal');
});

it('fails clearly when the node has no Anchor agent installed', function (): void {
    // The v4 shape, before its agent is enrolled.
    [$user, $node, $server] = createServerModel();
    $node->update(Node::factory()->withoutAgent()->raw());

    $this->actingAs($user)->postJson(
        "/api/client/v1/servers/{$server->uuid}/create-console-session",
        ['type' => 'novnc'],
    )->assertConflict()
        ->assertJsonPath('message', "This server's node does not have an Anchor agent installed.");
});

it('probes a stale Anchor before refusing the session', function (): void {
    // The Anchor is enrolled but its heartbeat has not landed in a while --
    // which can mean it cannot reach us, not that it is down. It must still be
    // reachable the other way round.
    [$user, $node, $server] = createServerModel();
    $node->update([
        ...Node::factory()->withAgent()->raw(),
        'agent_public_url' => 'https://agent.example.com',
        'agent_last_seen_at' => now()->subHour(),
        'agent_version' => '0.0.1-stale',
    ]);
    $node->refresh();

    Http::fake(['agent.example.com/api/v1/info' => Http::response([
        'version' => '0.1.0-alpha.1',
        'mode' => 'agent',
        'protocol' => ['min' => AnchorProtocol::VERSION, 'max' => AnchorProtocol::VERSION],
        'capabilities' => ['console.qemu.vnc', AnchorProtocol::PVE_PROXY_CAPABILITY],
    ]), '*/config' => Http::response(serverConfigFixture())]);

    $this->actingAs($user)->postJson(
        "/api/client/v1/servers/{$server->uuid}/create-console-session",
        ['type' => 'novnc'],
    )->assertCreated();

    // The probe stands in for a heartbeat, so the reported build and
    // capabilities are refreshed too.
    $node->refresh();
    expect($node->agent_version)->toBe('0.1.0-alpha.1')
        ->and($node->agent_capabilities)->toBe(['console.qemu.vnc', AnchorProtocol::PVE_PROXY_CAPABILITY])
        ->and($node->agent_last_seen_at->isAfter(now()->subMinute()))->toBeTrue();
});

it('still refuses the session when a stale Anchor cannot be reached either', function (): void {
    [$user, $node, $server] = createServerModel();
    $node->update([
        ...Node::factory()->withAgent()->raw(),
        'agent_public_url' => 'https://agent.example.com',
        'agent_last_seen_at' => now()->subHour(),
    ]);
    $node->refresh();

    Http::fake(['agent.example.com/api/v1/info' => Http::response(status: 502)]);

    $this->actingAs($user)->postJson(
        "/api/client/v1/servers/{$server->uuid}/create-console-session",
        ['type' => 'novnc'],
    )->assertConflict()
        ->assertJsonPath('code', 'anchor_unavailable')
        ->assertJsonPath('message', "The console isn't available right now. Try again later.");

    // Only staff are told the node's name.
    $this->actingAs(admin())->postJson(
        "/api/client/v1/servers/{$server->uuid}/create-console-session",
        ['type' => 'novnc'],
    )->assertConflict()
        ->assertJsonPath('message', "Anchor {$node->display_name} is not online with a compatible protocol version.");
});

it('does not probe an agent that was never enrolled', function (): void {
    // An unenrolled agent has no shared secret we could trust, so reaching
    // something at its URL proves nothing. Only a stale heartbeat is probed.
    [$user, $node, $server] = createServerModel();
    $node->update([
        ...Node::factory()->withoutAgent()->raw(),
        'agent_uuid' => (string) Str::uuid(),
        'agent_secret' => Str::random(64),
        'agent_public_url' => 'https://agent.example.com',
    ]);

    Http::fake();

    $this->actingAs($user)->postJson(
        "/api/client/v1/servers/{$server->uuid}/create-console-session",
        ['type' => 'novnc'],
    )->assertConflict();

    Http::assertNothingSent();
});

it('serves the latest deployment with its image and steps', function (): void {
    // Regression: this endpoint eager-loaded a `template` relation that stopped existing when
    // templates became images, so every call threw RelationNotFoundException. The progress
    // screen is its only caller and nothing covered it, which is how it stayed broken.
    [$owner, , $server] = createServerModel();

    $group = ImageGroup::create(['uuid' => (string) Str::uuid(), 'name' => 'grp']);
    $definition = ImageDefinition::create([
        'image_group_id' => $group->id,
        'name' => 'Debian 12',
        'ostype' => 'l26',
    ]);

    $deployment = Deployment::create([
        'server_id' => $server->id,
        'image_definition_id' => $definition->id,
        'image_version_id' => null,
        'type' => DeploymentType::INSTALL,
        'status' => DeploymentStatus::RUNNING,
        'should_start_on_completion' => false,
        'requested_at' => now(),
    ]);
    $deployment->steps()->create(['name' => 'configure', 'status' => DeploymentStatus::PENDING]);

    $this->actingAs($owner)
        ->getJson("/api/client/v1/servers/{$server->uuid}/deployment")
        ->assertOk()
        ->assertJsonPath('data.id', $deployment->id)
        ->assertJsonPath('data.image.name', 'Debian 12')
        ->assertJsonCount(1, 'data.steps')
        ->assertJsonPath('data.steps.0.name', 'configure');
});

it('answers no content when the server has never been deployed', function (): void {
    [$owner, , $server] = createServerModel();

    $this->actingAs($owner)
        ->getJson("/api/client/v1/servers/{$server->uuid}/deployment")
        ->assertNoContent();
});

it('says when the server\'s node can\'t be reached', function (): void {
    [$owner, $node, $server] = createServerModel();
    app(GuestStateCache::class)->put($node, [$server->vmid => PowerState::RUNNING->value]);

    $this->actingAs($owner)
        ->getJson("/api/client/v1/servers/{$server->uuid}")
        ->assertOk()
        ->assertJsonPath('data.is_node_unreachable', false)
        ->assertJsonPath('data.power_state', PowerState::RUNNING->value);

    $node->forceFill(['status' => NodeStatus::UNREACHABLE, 'status_checked_at' => now()])->save();

    $this->actingAs($owner)
        ->getJson("/api/client/v1/servers/{$server->uuid}")
        ->assertOk()
        ->assertJsonPath('data.is_node_unreachable', true)
        ->assertJsonPath('data.power_state', null);

    $this->getJson('/api/client/v1/servers')
        ->assertOk()
        ->assertJsonPath('data.0.is_node_unreachable', true)
        ->assertJsonPath('data.0.power_state', null);
});

it('lists the size of every disk of a single server', function (): void {
    [$owner, , $server] = createServerModel();
    $disk = ['storage_id' => $server->storage_id];
    $server->disks()->delete();
    $server->disks()->create([...$disk, 'size' => 30, 'interface' => 'scsi2', 'is_primary' => false, 'disk_index' => 2]);
    $server->disks()->create([...$disk, 'size' => 20, 'interface' => 'scsi1', 'is_primary' => false, 'disk_index' => 1]);
    $server->disks()->create([...$disk, 'size' => 10, 'interface' => 'scsi0', 'is_primary' => true, 'disk_index' => 0]);

    $this->actingAs($owner)
        ->getJson("/api/client/v1/servers/{$server->uuid}")
        ->assertOk()
        ->assertJsonPath('data.disk_sizes', [10, 20, 30]);

    $this->getJson('/api/client/v1/servers')
        ->assertOk()
        ->assertJsonMissingPath('data.0.disk_sizes');

    $this->actingAs(admin())
        ->getJson("/api/admin/servers/{$server->id}")
        ->assertOk()
        ->assertJsonPath('data.disk_sizes', [10, 20, 30]);
});

it("says when the server's VM is gone, and refuses what needs it", function (): void {
    [$owner, , $server] = createServerModel();
    Http::fake(['*' => Http::response(['message' => "Configuration file 'nodes/pve/qemu-server/{$server->vmid}.conf' does not exist"], 500)]);

    // Before the next poll finds out, Proxmox's own answer says it.
    $this->actingAs($owner)
        ->getJson("/api/client/v1/servers/{$server->uuid}/state")
        ->assertConflict()
        ->assertJsonPath('code', 'guest_missing');

    $server->raiseFlag(ServerFlagReason::GUEST_MISSING, ['vmid' => $server->vmid, 'node' => 'pve']);

    $this->getJson("/api/client/v1/servers/{$server->uuid}")
        ->assertOk()
        ->assertJsonPath('data.is_guest_missing', true)
        // The reason names the node, so it stays with admins.
        ->assertJsonPath('data.flag_reason', null);

    $this->postJson("/api/client/v1/servers/{$server->uuid}/power", ['command' => 'start'])
        ->assertConflict()
        ->assertJsonPath('code', 'guest_missing');
});

it('answers 503 without the node\'s address when the node does not respond', function (): void {
    [$owner, $node, $server] = createServerModel();
    Http::fake(fn () => throw new ConnectionException("cURL error 7: Failed to connect to {$node->fqdn}"));

    $response = $this->actingAs($owner)
        ->getJson("/api/client/v1/servers/{$server->uuid}/state")
        ->assertServiceUnavailable()
        ->assertExactJson([
            'message' => "Convoy couldn't reach the server's node.",
            'code' => 'node_unreachable',
        ]);

    expect($response->getContent())->not->toContain($node->fqdn);
});
