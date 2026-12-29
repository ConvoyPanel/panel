<?php

use App\Enums\Admin\AdminPermission;
use App\Enums\Api\ApiKeyType;
use App\Enums\Audit\AuditEvent;
use App\Enums\Network\AddressState;
use App\Enums\Server\DeploymentStatus;
use App\Enums\Server\DeploymentType;
use App\Enums\Server\OveragePenaltyAction;
use App\Enums\Server\ServerLifecycle;
use App\Jobs\Node\PollNodeStatusJob;
use App\Models\Address;
use App\Models\AddressBlock;
use App\Models\AddressBlockGroup;
use App\Models\AuditLog;
use App\Models\Backup;
use App\Models\Node;
use App\Models\Server;
use App\Models\ServerMigrationTransfer;
use App\Models\User;
use App\Support\HostnameResolver;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    $this->user = User::factory()->create([
        'is_root_admin' => true,
    ]);
    $this->node = Node::factory()->create();

    // No DNS in tests.
    $this->mock(HostnameResolver::class)->shouldReceive('resolves')
        ->andReturnUsing(fn (string $host) => ! str_contains($host, 'nowhere'));
});

function nodePayload(array $overrides = []): array
{
    return array_merge([
        'display_name' => 'Test Node',
        'name' => 'test-node',
        'fqdn' => 'example.com',
        'should_verify_tls' => true,
        'socket_count' => 2,
        'core_count' => 16,
        'cpu_count' => 32,
        'memory' => 64 * 1024 * 1024 * 1024, // 64GB
        'memory_overallocate' => 0,
    ], $overrides);
}

function liveNodeStatusPayload(): array
{
    return [
        'current-kernel' => [
            'version' => '#1 SMP PREEMPT_DYNAMIC',
            'release' => '6.14.8-2-pve',
            'sysname' => 'Linux',
            'machine' => 'x86_64',
        ],
        'cpuinfo' => [
            'cpus' => 32,
            'sockets' => 1,
            'cores' => 16,
            'model' => 'AMD EPYC',
            'flags' => 'fpu sse',
        ],
        'cpu' => 0.125,
        'loadavg' => ['0.50', '0.75', '1.00'],
        'memory' => [
            'used' => 32_000,
            'free' => 16_000,
            'available' => 24_000,
            'total' => 64_000,
        ],
        'swap' => ['used' => 1_000, 'free' => 3_000, 'total' => 4_000],
        'rootfs' => ['used' => 40_000, 'free' => 60_000, 'avail' => 55_000, 'total' => 100_000],
        'boot-info' => ['mode' => 'efi', 'secureboot' => true],
        'pveversion' => 'pve-manager/9.2.2',
        'uptime' => 90_061,
    ];
}

it('can fetch nodes', function (): void {
    $response = $this->actingAs($this->user)->getJson('/api/admin/nodes');

    $response->assertOk();
});

it('can fetch a node', function (): void {
    $response = $this->actingAs($this->user)->getJson("/api/admin/nodes/{$this->node->id}");

    $response->assertOk();
});

it('can fetch live node status', function (): void {
    Http::fake([
        '*/api2/json/nodes/*/status' => Http::response(['data' => liveNodeStatusPayload()], 200),
    ]);

    $response = $this->actingAs($this->user)->getJson(
        "/api/admin/nodes/{$this->node->id}/status",
    );

    $response->assertOk()
        ->assertJsonPath('data.cpu_usage', 0.125)
        ->assertJsonPath('data.load_average.1', 0.75)
        ->assertJsonPath('data.memory.available', 24_000)
        ->assertJsonPath('data.root_filesystem.total', 100_000)
        ->assertJsonPath('data.boot.mode', 'efi')
        ->assertJsonPath('data.uptime_seconds', 90_061);
});

it('handles optional live node status fields', function (): void {
    $payload = liveNodeStatusPayload();
    unset(
        $payload['cpuinfo']['flags'],
        $payload['memory']['available'],
        $payload['swap'],
        $payload['boot-info']['secureboot'],
    );

    Http::fake([
        '*/api2/json/nodes/*/status' => Http::response(['data' => $payload], 200),
    ]);

    $response = $this->actingAs($this->user)->getJson(
        "/api/admin/nodes/{$this->node->id}/status",
    );

    $response->assertOk()
        ->assertJsonPath('data.cpu.flags', '')
        ->assertJsonPath('data.memory.available', null)
        ->assertJsonPath('data.swap.total', 0)
        ->assertJsonPath('data.boot.secure_boot', null);
});

it('reports why live node status could not be read', function (): void {
    // The overview can only name a cause if the endpoint sends one, so an
    // unreachable node must classify rather than 500 anonymously.
    Http::fake([
        '*/api2/json/nodes/*/status' => fn () => throw new ConnectionException(
            'cURL error 60: SSL certificate problem: unable to get local issuer certificate',
        ),
    ]);

    $response = $this->actingAs($this->user)->getJson(
        "/api/admin/nodes/{$this->node->id}/status",
    );

    $response->assertStatus(503)->assertJsonPath('code', 'tls_error');
});

it('classifies a rejected token separately from an unreachable host', function (): void {
    // No Proxmox-Reason header, so this didn't come from Proxmox through Anchor
    // and the message decides.
    Http::fake([
        '*/api2/json/nodes/*/status' => Http::response(
            ['data' => null, 'errors' => ['authentication failure: no such token']],
            401,
        ),
    ]);

    $response = $this->actingAs($this->user)->getJson(
        "/api/admin/nodes/{$this->node->id}/status",
    );

    $response->assertStatus(503)->assertJsonPath('code', 'token_invalid');
});

it('classifies any 401 Proxmox sends through Anchor as Anchor\'s token rejected', function (): void {
    Http::fake([
        '*/api2/json/nodes/*/status' => Http::response(
            ['data' => null],
            401,
            ['Proxmox-Reason' => 'permission denied - invalid PVE ticket'],
        ),
    ]);

    $this->actingAs($this->user)
        ->getJson("/api/admin/nodes/{$this->node->id}/status")
        ->assertStatus(503)
        ->assertJsonPath('code', 'anchor_token_rejected');

    // The connection test on the settings page says the same.
    $this->actingAs($this->user)
        ->postJson("/api/admin/nodes/{$this->node->id}/test-connection", [
            'name' => $this->node->name,
            'fqdn' => $this->node->fqdn,
            'should_verify_tls' => false,
        ])
        ->assertJsonPath('data.success', false)
        ->assertJsonPath('data.error_code', 'anchor_token_rejected');
});

it('tests an edited address on an unsaved copy of the node, through its agent', function (): void {
    $this->node->update([
        'name' => 'stored-node',
        'fqdn' => 'stored.example.test',
        'should_verify_tls' => true,
        'agent_public_url' => null,
    ]);

    Http::fake([
        '*' => Http::response(['data' => liveNodeStatusPayload()], 200),
    ]);

    $response = $this->actingAs($this->user)->postJson(
        "/api/admin/nodes/{$this->node->id}/test-connection",
        [
            'name' => 'edited-node',
            'fqdn' => 'edited.example.test',
            'should_verify_tls' => false,
        ],
    );

    $response->assertCreated()->assertJsonPath('data.success', true);

    Http::assertSent(fn (Request $request) => $request->url() === 'https://edited.example.test:2115/api/v1/pve/api2/json/nodes/edited-node/status'
        && str_starts_with($request->header('Authorization')[0] ?? '', 'Bearer ')
    );

    $this->node->refresh();

    expect($this->node->name)->toBe('stored-node')
        ->and($this->node->fqdn)->toBe('stored.example.test')
        ->and($this->node->should_verify_tls)->toBeTrue();
});

it('can update a node', function (): void {
    $response = $this->actingAs($this->user)->putJson(
        "/api/admin/nodes/{$this->node->id}",
        nodePayload(),
    );

    $response->assertOk();
});

it('refuses an address the panel cannot resolve', function (string $fqdn, string $message): void {
    $this->actingAs($this->user)
        ->putJson("/api/admin/nodes/{$this->node->id}", nodePayload(['fqdn' => $fqdn]))
        ->assertStatus(422)
        ->assertJsonValidationErrors(['fqdn' => $message]);

    // Saved before the check, or since then gone from DNS: other settings still save.
    $this->node->update(['fqdn' => $fqdn]);

    $this->actingAs($this->user)
        ->putJson("/api/admin/nodes/{$this->node->id}", nodePayload(['fqdn' => $fqdn]))
        ->assertOk();
})->with([
    'a MagicDNS name' => ['pve-nowhere.tail1234.ts.net', 'which starts with 100.'],
    'any other name' => ['nowhere.example.com', 'or a name in public DNS.'],
]);

it('stores tags lowercased, de-duplicated and sorted', function (): void {
    $this->actingAs($this->user)
        ->putJson("/api/admin/nodes/{$this->node->id}", nodePayload(['tags' => ['NVMe', ' fra ', 'fra']]))
        ->assertOk()
        ->assertJsonPath('data.tags', ['fra', 'nvme']);

    expect($this->node->fresh()->tags)->toBe(['fra', 'nvme']);
});

it('refuses a tag with spaces or symbols', function (): void {
    $this->actingAs($this->user)
        ->putJson("/api/admin/nodes/{$this->node->id}", nodePayload(['tags' => ['frankfurt 1']]))
        ->assertJsonValidationErrors('tags.0');
});

it('filters nodes by every tag given, and lists the tags in use', function (): void {
    $fra = Node::factory()->create(['tags' => ['fra', 'nvme']]);
    Node::factory()->create(['tags' => ['fra']]);
    Node::factory()->create(['tags' => ['ams', 'nvme']]);

    $this->actingAs($this->user)
        ->getJson('/api/admin/nodes?filter[tags]=fra,nvme')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $fra->id);

    $this->actingAs($this->user)
        ->getJson('/api/admin/nodes/tags')
        ->assertOk()
        ->assertExactJson(['data' => ['ams', 'fra', 'nvme']]);
});

it('persists a per-node overage penalty override', function (): void {
    $response = $this->actingAs($this->user)->putJson(
        "/api/admin/nodes/{$this->node->id}",
        nodePayload(['overage_penalty' => ['action' => 'disconnect', 'rate' => null]]),
    );

    $response->assertOk();

    expect($this->node->refresh()->overage_penalty)->not->toBeNull()
        ->and($this->node->overage_penalty->action)
        ->toBe(OveragePenaltyAction::DISCONNECT);
});

it('clears a per-node overage penalty override back to inherit', function (): void {
    $this->node->update([
        'overage_penalty' => ['action' => 'throttle', 'rate' => 5_000_000],
    ]);
    expect($this->node->refresh()->overage_penalty)->not->toBeNull();

    // A null (rather than an omitted key) is how the settings UI says "inherit";
    // `sometimes|nullable` must treat it as a clear, not as "leave unchanged".
    $response = $this->actingAs($this->user)->putJson(
        "/api/admin/nodes/{$this->node->id}",
        nodePayload(['overage_penalty' => null]),
    );

    $response->assertOk();
    expect($this->node->refresh()->overage_penalty)->toBeNull();
});

it('exposes the node override and the global default it falls back to', function (): void {
    $this->node->update([
        'overage_penalty' => ['action' => 'throttle', 'rate' => 5_000_000],
    ]);

    $response = $this->actingAs($this->user)->getJson(
        "/api/admin/nodes/{$this->node->id}",
    );

    // The settings screen needs both: the node's own override, and the global
    // tier it would inherit if the override were cleared (the "effective" hint).
    $response->assertOk()
        ->assertJsonPath('data.overage_penalty.action', 'throttle')
        ->assertJsonPath('data.overage_penalty.rate', 5_000_000)
        ->assertJsonPath('data.default_overage_penalty.action', 'throttle')
        ->assertJsonPath('data.default_overage_penalty.rate', 1_000_000);
});

it('reports a null override when the node inherits', function (): void {
    $response = $this->actingAs($this->user)->getJson(
        "/api/admin/nodes/{$this->node->id}",
    );

    $response->assertOk()
        ->assertJsonPath('data.overage_penalty', null)
        ->assertJsonPath('data.default_overage_penalty.action', 'throttle');
});

it("can't downsize memory below what's allocated", function (): void {
    $node = Node::factory()->create([
        'memory' => 64 * 1024 * 1024 * 1024, // 64GB
    ]);

    Server::factory()->for($node)->for($this->user)->create([
        'memory' => 32 * 1024 * 1024 * 1024, // 32GB
    ]);

    $response = $this->actingAs($this->user)->putJson(
        "/api/admin/nodes/{$node->id}",
        nodePayload(['memory' => 16 * 1024 * 1024 * 1024]), // 16GB < 32GB allocated
    );

    $response->assertStatus(422);
});

it('can update node without false positive overallocation', function (): void {
    $node = Node::factory()->create([
        'memory' => 64 * 1024 * 1024 * 1024, // 64GB
    ]);

    Server::factory()->for($node)->for($this->user)->create([
        'memory' => 64 * 1024 * 1024 * 1024, // 64GB
    ]);

    $response = $this->actingAs($this->user)->putJson(
        "/api/admin/nodes/{$node->id}",
        nodePayload(['name' => 'new-name', 'memory' => 64 * 1024 * 1024 * 1024]),
    );

    $response->assertOk();
});

it('can delete a node', function (): void {
    $response = $this->actingAs($this->user)->deleteJson("/api/admin/nodes/{$this->node->id}");

    $response->assertNoContent();
});

it("can't delete a node with servers", function (): void {
    Server::factory()->for($this->node)->for($this->user)->create();

    $response = $this->actingAs($this->user)->deleteJson("/api/admin/nodes/{$this->node->id}");

    $response->assertConflict();
});

function nodeMigrationDeployment(Server $server)
{
    return $server->deployments()->create([
        'type' => DeploymentType::MIGRATE,
        'status' => DeploymentStatus::COMPLETED,
        'should_start_on_completion' => false,
        'requested_at' => now(),
    ]);
}

describe('forcing a node deletion', function (): void {
    it('removes the node and its servers from Convoy without contacting it', function (): void {
        Http::preventStrayRequests();
        $server = Server::factory()->for($this->node)->for($this->user)->create();
        $block = AddressBlock::factory()->for(AddressBlockGroup::factory(), 'addressBlockGroup')->create();
        $address = Address::factory()->for($block)->create([
            'server_id' => $server->id,
            'state' => AddressState::Assigned,
        ]);
        Backup::factory()->for($server)->create(['storage_id' => $server->storage_id, 'completed_at' => null]);

        $this->actingAs($this->user)
            ->deleteJson("/api/admin/nodes/{$this->node->id}", ['force' => true])
            ->assertNoContent();

        expect(Node::find($this->node->id))->toBeNull()
            ->and(Server::find($server->id))->toBeNull()
            ->and($address->fresh())
            ->server_id->toBeNull()
            ->state->toBe(AddressState::Available);

        $serverLog = AuditLog::where('event', AuditEvent::ADMIN_SERVER_DELETED->value)->sole();
        expect($serverLog->properties)->toMatchArray(['uuid' => $server->uuid, 'no_purge' => true, 'node_deleted' => true]);

        $nodeLog = AuditLog::where('event', AuditEvent::ADMIN_NODE_DELETED->value)->sole();
        expect($nodeLog->properties)->toMatchArray(['forced' => true, 'servers_deleted' => 1]);
    });

    it('takes the permission to delete servers, but not for a node without any', function (): void {
        $server = Server::factory()->for($this->node)->for($this->user)->create();
        $empty = Node::factory()->create();
        $network = operator([AdminPermission::NODES_MANAGE]);

        $this->actingAs($network)
            ->deleteJson("/api/admin/nodes/{$this->node->id}", ['force' => true])
            ->assertForbidden()
            ->assertJsonPath('code', 'permission_missing');
        expect($server->fresh())->not->toBeNull();

        $this->deleteJson("/api/admin/nodes/{$empty->id}", ['force' => true])->assertNoContent();

        $this->actingAs(operator([AdminPermission::NODES_MANAGE, AdminPermission::SERVERS_MANAGE]))
            ->deleteJson("/api/admin/nodes/{$this->node->id}", ['force' => true])
            ->assertNoContent();
        expect($server->fresh())->toBeNull();
    });

    it('takes the ability to write servers from a token', function (): void {
        Server::factory()->for($this->node)->for($this->user)->create();
        $delete = function (array $abilities) {
            $this->app['auth']->forgetGuards();
            $token = admin()->createToken('ci', ApiKeyType::APPLICATION, $abilities)->plainTextToken;

            return $this->withToken($token)->deleteJson("/api/application/v1/nodes/{$this->node->id}", ['force' => true]);
        };

        $delete(['nodes:write', 'servers:read'])
            ->assertForbidden()
            ->assertJsonPath('code', 'token_ability_missing')
            ->assertJsonPath('message', 'This token is missing the required ability: servers:write.');
        $delete(['nodes:write', 'servers:write'])->assertNoContent();
    });

    it('drops finished migrations of servers that moved off the node', function (): void {
        $other = Node::factory()->create();
        $moved = Server::factory()->for($other)->for($this->user)->create();
        ServerMigrationTransfer::create([
            'deployment_id' => nodeMigrationDeployment($moved)->id,
            'server_id' => $moved->id,
            'source_node_id' => $this->node->id,
            'destination_node_id' => $other->id,
            'source_vmid' => 150,
            'destination_vmid' => 900,
            'destination_storage' => 'local-lvm',
        ]);

        $this->actingAs($this->user)
            ->deleteJson("/api/admin/nodes/{$this->node->id}")
            ->assertNoContent();

        expect(Node::find($this->node->id))->toBeNull()
            ->and(Server::find($moved->id))->not->toBeNull()
            ->and(ServerMigrationTransfer::where('server_id', $moved->id)->exists())->toBeFalse();
    });

    it('refuses while a server is migrating to or from the node', function (): void {
        $other = Node::factory()->create();
        $moving = Server::factory()->for($other)->for($this->user)->create([
            'lifecycle' => ServerLifecycle::MIGRATING,
        ]);
        ServerMigrationTransfer::create([
            'deployment_id' => nodeMigrationDeployment($moving)->id,
            'server_id' => $moving->id,
            'source_node_id' => $other->id,
            'destination_node_id' => $this->node->id,
            'source_vmid' => 150,
            'destination_vmid' => 900,
            'destination_storage' => 'local-lvm',
        ]);
        $onNode = Server::factory()->for($this->node)->for($this->user)->create();

        $this->actingAs($this->user)
            ->deleteJson("/api/admin/nodes/{$this->node->id}", ['force' => true])
            ->assertConflict();

        expect(Node::find($this->node->id))->not->toBeNull()
            ->and(Server::find($onNode->id))->not->toBeNull()
            ->and(AuditLog::count())->toBe(0);
    });
});

it('records only the fields a node update changed', function (): void {
    $this->actingAs($this->user)
        ->putJson("/api/admin/nodes/{$this->node->id}", nodePayload())
        ->assertOk();

    $this->travel(5)->seconds();

    $this->actingAs($this->user)
        ->putJson("/api/admin/nodes/{$this->node->id}", nodePayload(['display_name' => 'Renamed Node']))
        ->assertOk();

    $entries = AuditLog::query()->forEvent(AuditEvent::ADMIN_NODE_UPDATED)->orderBy('id')->get();

    expect($entries)->toHaveCount(2)
        ->and($entries[1]->properties['changed'])->toBe(['display_name']);
});

it('leaves the Anchor identity and cluster CA out of a node update', function (): void {
    $this->node->update(['agent_uuid' => '11111111-1111-4111-8111-111111111111', 'tls_ca' => 'trusted-ca']);

    $this->actingAs($this->user)
        ->putJson("/api/admin/nodes/{$this->node->id}", nodePayload([
            'agent_uuid' => '22222222-2222-4222-8222-222222222222',
            'tls_ca' => 'swapped-ca',
        ]))
        ->assertOk();

    $node = $this->node->fresh();
    expect($node->agent_uuid)->toBe('11111111-1111-4111-8111-111111111111')
        ->and($node->tls_ca)->toBe('trusted-ca');
});

it('closes a node to new servers and sets its vCPU overallocation', function (): void {
    $this->actingAs($this->user)
        ->putJson("/api/admin/nodes/{$this->node->id}", nodePayload([
            'is_accepting_servers' => false,
            'cpu_overallocate' => 200,
        ]))
        ->assertOk()
        ->assertJsonPath('data.is_accepting_servers', false)
        ->assertJsonPath('data.cpu_overallocate', 200);

    // Null puts the vCPUs back to no limit; leaving the switch out leaves it as it is.
    $this->actingAs($this->user)
        ->putJson("/api/admin/nodes/{$this->node->id}", nodePayload(['cpu_overallocate' => null]))
        ->assertOk()
        ->assertJsonPath('data.is_accepting_servers', false)
        ->assertJsonPath('data.cpu_overallocate', null);
});

it('changes only the fields that are given', function (): void {
    // More is allocated than the node has, which only a change of its memory has to answer for.
    Server::factory()->for($this->node)->for($this->user)->create(['memory' => $this->node->memory * 2]);
    $attributes = fn () => Arr::except($this->node->fresh()->getAttributes(), 'updated_at');
    $before = $attributes();
    $patch = fn (array $fields) => $this->actingAs($this->user)->patchJson("/api/admin/nodes/{$this->node->id}", $fields);

    $patch(['is_accepting_servers' => false])->assertOk()->assertJsonPath('data.is_accepting_servers', false);

    expect(array_keys(array_diff_assoc($attributes(), $before)))->toBe(['is_accepting_servers'])
        ->and(AuditLog::query()->forEvent(AuditEvent::ADMIN_NODE_UPDATED)->sole()->properties['changed'])
        ->toBe(['is_accepting_servers']);

    $patch(['is_accepting_servers' => true])->assertOk()->assertJsonPath('data.is_accepting_servers', true);
    $patch(['memory_overallocate' => 50])->assertJsonValidationErrorFor('memory');
    $patch(['memory_overallocate' => 100])->assertOk();
    $patch(['display_name' => ''])->assertJsonValidationErrorFor('display_name');
    $patch(['fqdn' => 'nowhere.example.com'])->assertJsonValidationErrorFor('fqdn');
});

it('sets the nameservers servers built on the node get', function (): void {
    $this->actingAs($this->user)
        ->putJson("/api/admin/nodes/{$this->node->id}", nodePayload(['nameservers' => ['9.9.9.9', '2620:fe::fe']]))
        ->assertOk()
        ->assertJsonPath('data.nameservers', ['9.9.9.9', '2620:fe::fe']);

    $this->actingAs($this->user)
        ->putJson("/api/admin/nodes/{$this->node->id}", nodePayload(['nameservers' => ['resolver.example']]))
        ->assertJsonValidationErrorFor('nameservers.0');

    $this->actingAs($this->user)
        ->putJson("/api/admin/nodes/{$this->node->id}", nodePayload(['nameservers' => null]))
        ->assertOk()
        ->assertJsonPath('data.nameservers', null);
});

it('takes an address the way it is copied, and says at the field when it is no use', function (): void {
    $this->node->update(['agent_public_url' => null]);
    Http::fake(['*' => Http::response(['data' => liveNodeStatusPayload()], 200)]);
    $test = fn (string $address) => $this->actingAs($this->user)->postJson(
        "/api/admin/nodes/{$this->node->id}/test-connection",
        ['name' => 'pve', 'fqdn' => $address, 'should_verify_tls' => false],
    );

    $test('https://edited.example.test:2115/')->assertJsonPath('data.success', true);
    Http::assertSent(fn (Request $request) => str_starts_with($request->url(), 'https://edited.example.test:2115/api/v1/'));

    $test('nowhere.example.test')->assertJsonValidationErrorFor('fqdn');
    $test('')->assertJsonValidationErrorFor('fqdn');

    $this->actingAs($this->user)
        ->putJson("/api/admin/nodes/{$this->node->id}", nodePayload(['fqdn' => 'https://saved.example.test/']))
        ->assertOk()
        ->assertJsonPath('data.fqdn', 'saved.example.test');
});

it('checks a node again right after its address changed', function (): void {
    $this->actingAs($this->user)
        ->putJson("/api/admin/nodes/{$this->node->id}", nodePayload(['display_name' => 'Renamed', 'fqdn' => $this->node->fqdn, 'name' => $this->node->name, 'should_verify_tls' => $this->node->should_verify_tls]))
        ->assertOk();
    Queue::assertNotPushed(PollNodeStatusJob::class);

    $this->actingAs($this->user)
        ->putJson("/api/admin/nodes/{$this->node->id}", nodePayload(['fqdn' => 'moved.example.test']))
        ->assertOk();
    Queue::assertPushed(PollNodeStatusJob::class);
});
