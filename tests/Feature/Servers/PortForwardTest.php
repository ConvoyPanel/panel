<?php

use App\Enums\Server\ServerPermission;
use App\Jobs\Node\SyncPortForwardsJob;
use App\Models\Address;
use App\Models\NetworkInterface;
use App\Models\PortForward;
use App\Models\User;
use App\Services\Anchor\AnchorPortForwardClient;
use App\Services\Api\CreateApplicationTokenService;
use App\Services\Nodes\PortForwardSyncService;
use App\Support\Anchor\AnchorPortForwardProtocol;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

beforeEach(function (): void {
    Cache::flush();

    [$this->owner, $this->node, $this->server] = createServerModel();

    $this->node->forceFill([
        'fqdn' => 'pve-01.example.com',
        'agent_uuid' => (string) Str::uuid(),
        'agent_secret' => str_repeat('k', 32),
        'agent_public_url' => 'https://anchor.example.com',
        'agent_enrolled_at' => now(),
        'agent_last_seen_at' => now(),
        'agent_protocol_min' => 1,
        'agent_protocol_max' => 1,
        'agent_capabilities' => [AnchorPortForwardProtocol::CAPABILITY],
    ])->save();

    $this->interface = NetworkInterface::create([
        'node_id' => $this->node->id,
        'name' => 'natnet',
        'sdn_zone' => 'natnet',
        'port_forward_start' => 20000,
        'port_forward_end' => 20009,
        'port_forward_limit' => 3,
    ]);

    $this->server->update(['network_interface_id' => $this->interface->id]);

    Address::factory()->create([
        'server_id' => $this->server->id,
        'ip' => '10.98.0.5',
    ]);

    $this->pushes = [];

    Http::fake([
        'https://anchor.example.com/api/v1/port-forwards' => function (Request $request) {
            $this->pushes[] = $request;

            return Http::response(['applied' => count(json_decode($request->body(), true)['forwards'])]);
        },
    ]);
});

/**
 * Runs the sync jobs queued since the last call. The suite fakes the queue, so
 * nothing reaches the agent until they are run.
 */
function runPortForwardSyncs(object $test): void
{
    $jobs = Queue::pushed(SyncPortForwardsJob::class)->values();

    $jobs->slice($test->syncsRun ?? 0)->each(fn (SyncPortForwardsJob $job) => app()->call([$job, 'handle']));

    $test->syncsRun = $jobs->count();
}

/** The forwards in the last push to the agent, after running queued syncs. */
function lastPush(object $test): array
{
    runPortForwardSyncs($test);

    return json_decode(end($test->pushes)->body(), true)['forwards'];
}

function portForwardClaims(Request $request): array
{
    $token = Str::after($request->header('Authorization')[0], 'Bearer ');

    return json_decode(base64_decode(strtr(explode('.', $token)[1], '-_', '+/')), true);
}

it('sends the forwards again to a node that enrolled again', function (): void {
    PortForward::create(['server_id' => $this->server->id, 'protocol' => 'tcp', 'public_port' => 20000, 'private_port' => 22]);
    $sync = fn () => app(PortForwardSyncService::class)->sync($this->node->refresh());

    $sync();
    $sync();
    expect($this->pushes)->toHaveCount(1);

    $this->node->forceFill(['agent_enrolled_at' => now()->addMinute()])->save();
    $sync();
    expect($this->pushes)->toHaveCount(2);
});

it('shows what this server can forward', function (): void {
    $this->actingAs($this->owner)
        ->getJson("/api/client/v1/servers/{$this->server->uuid}/port-forwards")
        ->assertOk()
        ->assertJsonPath('data.unavailable_reason', null)
        ->assertJsonPath('data.range_start', 20000)
        ->assertJsonPath('data.range_end', 20009)
        ->assertJsonPath('data.limit', 3)
        ->assertJsonPath('data.public_address', 'pve-01.example.com')
        ->assertJsonPath('data.private_address', '10.98.0.5')
        ->assertJsonPath('data.forwards', []);
});

it('picks the first free port and hands the agent the full set', function (): void {
    $this->actingAs($this->owner)
        ->postJson("/api/client/v1/servers/{$this->server->uuid}/port-forwards", [
            'protocol' => 'tcp',
            'public_port' => 20000,
            'private_port' => 22,
        ])
        ->assertCreated()
        ->assertJsonPath('data.public_port', 20000);

    $this->actingAs($this->owner)
        ->postJson("/api/client/v1/servers/{$this->server->uuid}/port-forwards", [
            'protocol' => 'both',
            'private_port' => 25565,
            'description' => 'Game server',
        ])
        ->assertCreated()
        ->assertJsonPath('data.public_port', 20001)
        ->assertJsonPath('data.protocol', 'both');

    expect(lastPush($this))->toBe([
        ['protocol' => 'tcp', 'port' => 20000, 'destination' => '10.98.0.5', 'destination_port' => 22],
        ['protocol' => 'tcp', 'port' => 20001, 'destination' => '10.98.0.5', 'destination_port' => 25565],
        ['protocol' => 'udp', 'port' => 20001, 'destination' => '10.98.0.5', 'destination_port' => 25565],
    ]);

    runPortForwardSyncs($this);
    $request = end($this->pushes);
    $claims = portForwardClaims($request);

    expect($request->method())->toBe('PUT')
        ->and($claims['aud'])->toBe($this->node->agent_uuid)
        ->and($claims['port_forwards'])->toBe(['sha256' => hash('sha256', $request->body())]);
});

it('refuses a port outside the range or already forwarded on the node', function (): void {
    [, , $neighbor] = createServerModel();
    $neighbor->update(['node_id' => $this->node->id, 'network_interface_id' => $this->interface->id]);
    PortForward::create(['server_id' => $neighbor->id, 'protocol' => 'tcp', 'public_port' => 20005, 'private_port' => 80]);

    $store = fn (array $body) => $this->actingAs($this->owner)
        ->postJson("/api/client/v1/servers/{$this->server->uuid}/port-forwards", ['private_port' => 22, ...$body]);

    $store(['protocol' => 'tcp', 'public_port' => 30000])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['public_port' => '20000 to 20009']);

    $store(['protocol' => 'both', 'public_port' => 20005])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['public_port' => 'already forwarded']);

    // Same port, other protocol: no clash.
    $store(['protocol' => 'udp', 'public_port' => 20005])->assertCreated();
});

it('stops at the per-server limit', function (): void {
    foreach ([22, 80, 443] as $port) {
        $this->actingAs($this->owner)
            ->postJson("/api/client/v1/servers/{$this->server->uuid}/port-forwards", ['protocol' => 'tcp', 'private_port' => $port])
            ->assertCreated();
    }

    $this->actingAs($this->owner)
        ->postJson("/api/client/v1/servers/{$this->server->uuid}/port-forwards", ['protocol' => 'tcp', 'private_port' => 8080])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['public_port' => '3 port forwards']);
});

it('is unavailable on a bridge without forwarding or a node without the agent', function (): void {
    $this->node->forceFill(['agent_capabilities' => []])->save();

    $this->actingAs($this->owner)
        ->getJson("/api/client/v1/servers/{$this->server->uuid}/port-forwards")
        ->assertJsonPath('data.unavailable_reason', 'no-agent');

    $this->actingAs($this->owner)
        ->postJson("/api/client/v1/servers/{$this->server->uuid}/port-forwards", ['protocol' => 'tcp', 'private_port' => 22])
        ->assertUnprocessable();

    $this->interface->update(['port_forward_start' => null, 'port_forward_end' => null]);

    $this->actingAs($this->owner)
        ->getJson("/api/client/v1/servers/{$this->server->uuid}/port-forwards")
        ->assertJsonPath('data.unavailable_reason', 'not-enabled')
        ->assertJsonPath('data.public_address', null);

    runPortForwardSyncs($this);
    expect($this->pushes)->toBe([]);
});

it('changes and deletes a forward', function (): void {
    $this->actingAs($this->owner)
        ->postJson("/api/client/v1/servers/{$this->server->uuid}/port-forwards", ['protocol' => 'tcp', 'private_port' => 22])
        ->assertCreated();

    $forward = PortForward::query()->sole();

    $this->actingAs($this->owner)
        ->putJson("/api/client/v1/servers/{$this->server->uuid}/port-forwards/{$forward->id}", [
            'protocol' => 'tcp',
            'public_port' => 20009,
            'private_port' => 2222,
        ])
        ->assertOk()
        ->assertJsonPath('data.public_port', 20009);

    expect(lastPush($this))->toBe([
        ['protocol' => 'tcp', 'port' => 20009, 'destination' => '10.98.0.5', 'destination_port' => 2222],
    ]);

    $this->actingAs($this->owner)
        ->deleteJson("/api/client/v1/servers/{$this->server->uuid}/port-forwards/{$forward->id}")
        ->assertNoContent();

    expect(PortForward::query()->count())->toBe(0)
        ->and(lastPush($this))->toBe([]);
});

it('does not reach another server’s forward', function (): void {
    [$otherOwner, , $other] = createServerModel();
    $forward = PortForward::create(['server_id' => $other->id, 'protocol' => 'tcp', 'public_port' => 20003, 'private_port' => 22]);

    $this->actingAs($this->owner)
        ->deleteJson("/api/client/v1/servers/{$this->server->uuid}/port-forwards/{$forward->id}")
        ->assertNotFound();

    expect($forward->fresh())->not->toBeNull();
});

it('needs the firewall permissions', function (): void {
    $reader = subuser($this->server, [ServerPermission::FIREWALL_READ]);

    $this->actingAs($reader)
        ->getJson("/api/client/v1/servers/{$this->server->uuid}/port-forwards")
        ->assertOk();

    $this->actingAs($reader)
        ->postJson("/api/client/v1/servers/{$this->server->uuid}/port-forwards", ['protocol' => 'tcp', 'private_port' => 22])
        ->assertForbidden();

    $nobody = subuser($this->server, []);

    $this->actingAs($nobody)
        ->getJson("/api/client/v1/servers/{$this->server->uuid}/port-forwards")
        ->assertForbidden();
});

it('takes a deleted server’s forwards off the node', function (): void {
    $this->actingAs($this->owner)
        ->postJson("/api/client/v1/servers/{$this->server->uuid}/port-forwards", ['protocol' => 'tcp', 'private_port' => 22])
        ->assertCreated();

    $this->server->delete();

    expect(lastPush($this))->toBe([]);
});

it('skips the agent when it already has the current set', function (): void {
    $this->actingAs($this->owner)
        ->postJson("/api/client/v1/servers/{$this->server->uuid}/port-forwards", ['protocol' => 'tcp', 'private_port' => 22])
        ->assertCreated();

    runPortForwardSyncs($this);
    expect($this->pushes)->toHaveCount(1);

    $this->artisan('nodes:sync-port-forwards')->assertSuccessful();
    runPortForwardSyncs($this);

    expect($this->pushes)->toHaveCount(1);

    Cache::flush();
    $this->artisan('nodes:sync-port-forwards')->assertSuccessful();
    runPortForwardSyncs($this);

    expect($this->pushes)->toHaveCount(2);
});

it('leaves out forwards it cannot apply', function (): void {
    [, , $elsewhere] = createServerModel();
    PortForward::create(['server_id' => $elsewhere->id, 'protocol' => 'tcp', 'public_port' => 20004, 'private_port' => 22]);

    [, , $noAddress] = createServerModel();
    $noAddress->update(['node_id' => $this->node->id, 'network_interface_id' => $this->interface->id]);
    PortForward::create(['server_id' => $noAddress->id, 'protocol' => 'tcp', 'public_port' => 20006, 'private_port' => 22]);

    $this->actingAs($this->owner)
        ->postJson("/api/client/v1/servers/{$this->server->uuid}/port-forwards", ['protocol' => 'udp', 'private_port' => 53])
        ->assertCreated();

    expect(lastPush($this))->toBe([
        ['protocol' => 'udp', 'port' => 20000, 'destination' => '10.98.0.5', 'destination_port' => 53],
    ]);
});

it('takes forwards off the node when forwarding is switched off on the bridge', function (): void {
    $admin = User::factory()->create(['is_root_admin' => true]);

    $this->actingAs($this->owner)
        ->postJson("/api/client/v1/servers/{$this->server->uuid}/port-forwards", ['protocol' => 'tcp', 'private_port' => 22])
        ->assertCreated();

    $this->actingAs($admin)
        ->putJson("/api/admin/nodes/{$this->node->id}/network-interfaces/{$this->interface->id}", [
            'name' => 'natnet',
            'port_forward_start' => null,
            'port_forward_end' => null,
        ])
        ->assertOk();

    expect(lastPush($this))->toBe([]);
});

it('manages a server\'s forwards with an application token', function (): void {
    $token = app(CreateApplicationTokenService::class)
        ->handle(User::factory()->create(['is_root_admin' => true]), 'billing', ['*'])
        ->plainTextToken;
    $url = "/api/application/v1/servers/{$this->server->uuid}/port-forwards";

    $id = $this->withToken($token)
        ->postJson($url, ['protocol' => 'tcp', 'private_port' => 22])
        ->assertCreated()
        ->assertJsonPath('data.public_port', 20000)
        ->json('data.id');

    $this->withToken($token)->getJson($url)->assertOk()->assertJsonCount(1, 'data.forwards');

    $this->withToken($token)
        ->putJson("{$url}/{$id}", ['protocol' => 'udp', 'public_port' => 20005, 'private_port' => 53])
        ->assertOk()
        ->assertJsonPath('data.public_port', 20005);

    $this->withToken($token)->deleteJson("{$url}/{$id}")->assertNoContent();

    expect(PortForward::query()->count())->toBe(0);
});

it('sends the bridge\'s public address only to an agent that takes it', function (): void {
    $this->interface->update(['public_address' => '203.0.113.7']);
    PortForward::create(['server_id' => $this->server->id, 'protocol' => 'tcp', 'public_port' => 20001, 'private_port' => 22]);
    $service = app(PortForwardSyncService::class);

    expect($service->desiredFor($this->node)[0])->not->toHaveKey('address');

    $this->node->update(['agent_capabilities' => [AnchorPortForwardProtocol::CAPABILITY, AnchorPortForwardProtocol::ADDRESS_CAPABILITY]]);
    expect($service->desiredFor($this->node)[0]['address'])->toBe('203.0.113.7');

    // A host name can't be matched on.
    $this->interface->update(['public_address' => 'nat.example.com']);
    expect($service->desiredFor($this->node)[0])->not->toHaveKey('address');
});

it('shows a forward the node refused, and sends the set again until it is in place', function (): void {
    $refused = [['protocol' => 'udp', 'port' => 20001, 'reason' => 'port 20001 is in use on this node']];
    $client = Mockery::mock(AnchorPortForwardClient::class);
    $client->shouldReceive('apply')->times(2)->andReturn($refused, []);
    $this->app->instance(AnchorPortForwardClient::class, $client);

    PortForward::create(['server_id' => $this->server->id, 'protocol' => 'both', 'public_port' => 20001, 'private_port' => 22]);
    PortForward::create(['server_id' => $this->server->id, 'protocol' => 'tcp', 'public_port' => 20002, 'private_port' => 80]);
    $service = app(PortForwardSyncService::class);
    $url = "/api/client/v1/servers/{$this->server->uuid}/port-forwards";

    $service->sync($this->node);

    $this->actingAs($this->owner)->getJson($url)
        ->assertJsonPath('data.forwards.0.is_refused', true)
        ->assertJsonPath('data.forwards.0.refused_reason', null)
        ->assertJsonPath('data.forwards.1.is_refused', false);
    $this->actingAs(admin())->getJson($url)
        ->assertJsonPath('data.forwards.0.refused_reason', 'port 20001 is in use on this node');

    // An application token signs in as the system rather than as an administrator.
    $token = app(CreateApplicationTokenService::class)
        ->handle(User::factory()->create(['is_root_admin' => true]), 'billing', ['*'])
        ->plainTextToken;
    app('auth')->forgetGuards();
    $this->withToken($token)->getJson("/api/application/v1/servers/{$this->server->id}/port-forwards")
        ->assertJsonPath('data.forwards.0.refused_reason', 'port 20001 is in use on this node');

    $service->sync($this->node);
    $service->sync($this->node);

    expect(PortForward::query()->whereNotNull('refused_reason')->exists())->toBeFalse();
});

it('shows customers the node\'s address only when they can reach it', function (string $fqdn, ?string $shown): void {
    $this->node->update(['fqdn' => $fqdn]);

    $this->actingAs($this->owner)
        ->getJson("/api/client/v1/servers/{$this->server->uuid}/port-forwards")
        ->assertJsonPath('data.public_address', $shown);

    // One an admin entered always wins.
    $this->interface->update(['public_address' => '203.0.113.9']);
    $this->getJson("/api/client/v1/servers/{$this->server->uuid}/port-forwards")
        ->assertJsonPath('data.public_address', '203.0.113.9');
})->with([
    'a public name' => ['pve-02.example.com', 'pve-02.example.com'],
    'a public address' => ['8.8.8.8', '8.8.8.8'],
    'a Tailscale address' => ['100.101.102.103', null],
    'a Tailscale name' => ['pve.tail1234.ts.net', null],
    'a private address' => ['10.0.0.4', null],
    'a single-label name' => ['pve', null],
]);
