<?php

use App\Enums\Audit\AuditEvent;
use App\Enums\Node\NodeStatus;
use App\Jobs\Node\EnableClusterFirewallJob;
use App\Jobs\Server\ConfigureVmJob;
use App\Models\AuditLog;
use App\Models\Cluster;
use App\Models\Node;
use App\Models\Server;
use App\Models\User;
use App\Services\Nodes\ClusterFirewallService;
use App\Services\Servers\VmSyncService;
use App\Support\Anchor\AnchorProtocol;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/*
 * Proxmox enforces no guest firewall while the datacenter firewall is off, as
 * it is on a fresh install. Convoy records whether it is on and turns it on
 * only when an admin approves it, without changing what reaches anything.
 */

function firewallCluster(): array
{
    $cluster = Cluster::factory()->create(['member_names' => ['pve-a', 'pve-b']]);
    $node = Node::factory()->withAgent()->create([
        'name' => 'pve-a',
        'cluster_id' => $cluster->id,
        'agent_capabilities' => [AnchorProtocol::PVE_PROXY_CAPABILITY],
        'status' => NodeStatus::ONLINE,
        'status_checked_at' => now(),
    ]);

    return [$cluster, $node];
}

function firewallServer(Node $node): Server
{
    [, , $server] = createServerModel();
    $server->forceFill(['node_id' => $node->id])->save();

    return $server->refresh();
}

/** The PUTs Proxmox received, in order, as [path, body]. */
function firewallWrites(): array
{
    return Http::recorded(fn (Request $request) => $request->method() === 'PUT')
        ->map(fn (array $pair) => [parse_url($pair[0]->url(), PHP_URL_PATH), $pair[0]->data()])
        ->values()
        ->all();
}

describe('a guest built from an image', function (): void {
    it('gets the policies its firewall page shows', function (): void {
        fakeProxmox([
            '*/firewall/ipset*' => Http::response(['data' => []]),
            '*/firewall/options' => Http::response(['data' => ['enable' => 1, 'ipfilter' => 1]]),
        ]);
        [, , $server] = createServerModel();

        app(VmSyncService::class)->handle($server->refresh(), freshGuest: true);

        Http::assertSent(fn (Request $request) => $request->method() === 'PUT'
            && str_ends_with($request->url(), "/qemu/{$server->vmid}/firewall/options")
            && $request->data() === ['policy_in' => 'ACCEPT', 'policy_out' => 'ACCEPT']);
    });

    it('keeps a policy that is already set', function (): void {
        fakeProxmox([
            '*/firewall/ipset*' => Http::response(['data' => []]),
            '*/firewall/options' => Http::response(['data' => ['enable' => 1, 'policy_in' => 'DROP']]),
        ]);
        [, , $server] = createServerModel();

        app(VmSyncService::class)->handle($server->refresh(), freshGuest: true);

        Http::assertSent(fn (Request $request) => $request->method() === 'PUT'
            && str_ends_with($request->url(), '/firewall/options')
            && $request->data() === ['policy_out' => 'ACCEPT']);
    });

    it('is not touched by a later sync', function (): void {
        fakeProxmox([
            '*/firewall/ipset*' => Http::response(['data' => []]),
            '*/firewall/options' => Http::response(['data' => ['enable' => 1]]),
        ]);
        [, , $server] = createServerModel();

        app(VmSyncService::class)->handle($server->refresh());

        Http::assertNotSent(fn (Request $request) => $request->method() === 'PUT'
            && isset($request->data()['policy_in']));
    });

    it('gets them again after a rebuild, which deletes the old ones with the guest', function (): void {
        // What Proxmox has once the rebuild recreated the guest: the options
        // the network sync writes, and no rules or policies.
        fakeProxmox([
            '*/firewall/ipset*' => Http::response(['data' => []]),
            '*/firewall/options' => Http::response(['data' => ['enable' => 1, 'ipfilter' => 1]]),
        ]);
        [$user, , $server] = createServerModel();

        $this->actingAs($user)->withSession(confirmedSession())
            ->postJson("/api/client/v1/servers/{$server->uuid}/settings/reinstall", [
                'image_uuid' => installableImage()->uuid,
                'account_password' => 'Correct-Horse-9',
                'should_start_on_completion' => false,
            ])
            ->assertAccepted();

        $deployment = $server->deployments()->sole();
        $steps = $deployment->steps()->pluck('name')->all();
        expect($steps)->toContain('delete-vm', 'configure')
            ->and(array_search('delete-vm', $steps))->toBeLessThan(array_search('configure', $steps));

        (new ConfigureVmJob($deployment->steps()->where('name', 'configure')->sole()))
            ->handle(app(VmSyncService::class));

        Http::assertSent(fn (Request $request) => $request->method() === 'PUT'
            && str_ends_with($request->url(), "/qemu/{$server->vmid}/firewall/options")
            && $request->data() === ['policy_in' => 'ACCEPT', 'policy_out' => 'ACCEPT']);
    });
});

describe('checking', function (): void {
    it('records whether the datacenter firewall is on', function (array $options, bool $expected): void {
        [$cluster] = firewallCluster();
        Http::fake(['*/cluster/firewall/options' => Http::response(['data' => $options])]);

        app(ClusterFirewallService::class)->refresh($cluster);

        expect($cluster->fresh())
            ->firewall_enforced->toBe($expected)
            ->firewall_checked_at->not->toBeNull();
    })->with([
        'never configured' => [[], false],
        'off' => [['enable' => 0], false],
        'on' => [['enable' => 1, 'policy_in' => 'DROP'], true],
    ]);

    it('keeps the last state when no member answers', function (): void {
        [$cluster, $node] = firewallCluster();
        $cluster->forceFill(['firewall_enforced' => false])->save();
        $node->forceFill(['status' => NodeStatus::UNREACHABLE])->save();
        Http::fake();

        expect(app(ClusterFirewallService::class)->refresh($cluster))->toBeFalse();
        Http::assertNothingSent();
    });
});

describe('turning it on', function (): void {
    beforeEach(function (): void {
        [$this->cluster, $this->node] = firewallCluster();
        $this->server = firewallServer($this->node);
    });

    function fakeEnable(array $overrides = []): void
    {
        Http::fake($overrides + [
            '*/cluster/status' => Http::response(['data' => [
                ['type' => 'cluster', 'name' => 'lab'],
                ['type' => 'node', 'name' => 'pve-a'],
                ['type' => 'node', 'name' => 'pve-b'],
            ]]),
            // pve-a's host firewall was never configured; an admin set pve-b's.
            '*/nodes/pve-a/firewall/options' => Http::response(['data' => []]),
            '*/nodes/pve-b/firewall/options' => Http::response(['data' => ['enable' => 1]]),
            '*/qemu/*/config' => Http::response(serverConfigFixture()),
            '*/qemu/*/firewall/options' => Http::response(['data' => ['enable' => 1, 'ipfilter' => 1]]),
            '*/cluster/firewall/options' => Http::response(['data' => null]),
        ]);
    }

    it('prepares every member and server before it turns the firewall on', function (): void {
        fakeEnable();

        app(ClusterFirewallService::class)->enable($this->cluster);

        $writes = firewallWrites();

        expect($writes)->toHaveCount(3)
            ->and($writes[0])->toBe(['/api/v1/pve/api2/json/nodes/pve-a/firewall/options', ['enable' => 0]])
            ->and($writes[1][0])->toEndWith("/qemu/{$this->server->vmid}/firewall/options")
            ->and($writes[1][1])->toBe(['policy_in' => 'ACCEPT', 'policy_out' => 'ACCEPT'])
            // Last, once nothing is left that it would cut off.
            ->and($writes[2])->toBe(['/api/v1/pve/api2/json/cluster/firewall/options', ['enable' => 1]]);

        expect($this->cluster->fresh())
            ->firewall_enforced->toBeTrue()
            ->firewall_enabling_at->toBeNull()
            ->firewall_error->toBeNull();
    });

    it('leaves the firewall off when a server cannot be prepared', function (): void {
        fakeEnable([
            '*/qemu/*/firewall/options' => fn (Request $request) => $request->method() === 'PUT'
                ? Http::response(null, 500, [AnchorProtocol::PVE_REASON_HEADER => 'pve-firewall busy'])
                : Http::response(['data' => []]),
        ]);

        expect(fn () => app(ClusterFirewallService::class)->enable($this->cluster))->toThrow(Exception::class);

        Http::assertNotSent(fn (Request $request) => $request->method() === 'PUT'
            && str_ends_with($request->url(), '/cluster/firewall/options'));
        expect($this->cluster->fresh()->firewall_enforced)->not->toBeTrue();
    });

    it('skips a server whose guest is not built yet', function (): void {
        fakeEnable([
            '*/qemu/*/firewall/options' => Http::response(null, 500, [AnchorProtocol::PVE_REASON_HEADER => "Configuration file 'nodes/pve-a/qemu-server/100.conf' does not exist"]),
        ]);

        app(ClusterFirewallService::class)->enable($this->cluster);

        expect($this->cluster->fresh()->firewall_enforced)->toBeTrue();
    });

    it('says why it failed', function (): void {
        $this->cluster->forceFill(['firewall_enabling_at' => now()])->save();

        (new EnableClusterFirewallJob($this->cluster->id))->failed(new RuntimeException('No node in this cluster can be reached.'));

        expect($this->cluster->fresh())
            ->firewall_enabling_at->toBeNull()
            ->firewall_error->toBe('No node in this cluster can be reached.');
    });
});

describe('approving', function (): void {
    it('queues the change and records who approved it', function (): void {
        Queue::fake();
        [$cluster] = firewallCluster();
        $cluster->forceFill(['firewall_enforced' => false, 'firewall_error' => 'earlier failure'])->save();

        $this->actingAs(admin())
            ->postJson("/api/admin/clusters/{$cluster->id}/firewall/enable")
            ->assertNoContent();

        Queue::assertPushed(EnableClusterFirewallJob::class);
        expect($cluster->fresh())
            ->firewall_enabling_at->not->toBeNull()
            ->firewall_error->toBeNull();
        expect(AuditLog::query()->where('event', AuditEvent::ADMIN_CLUSTER_FIREWALL_APPROVED)->exists())->toBeTrue();
    });

    it('refuses when the firewall is on or already being turned on', function (array $state): void {
        Queue::fake();
        [$cluster] = firewallCluster();
        $cluster->forceFill($state)->save();

        $this->actingAs(admin())
            ->postJson("/api/admin/clusters/{$cluster->id}/firewall/enable")
            ->assertConflict();

        Queue::assertNothingPushed();
    })->with([
        'on' => [['firewall_enforced' => true]],
        'running' => [['firewall_enforced' => false, 'firewall_enabling_at' => now()]],
    ]);

    it('needs nodes.manage', function (): void {
        Queue::fake();
        [$cluster] = firewallCluster();

        $this->actingAs(User::factory()->create(['is_root_admin' => false]))
            ->postJson("/api/admin/clusters/{$cluster->id}/firewall/enable")
            ->assertForbidden();

        Queue::assertNothingPushed();
    });

    it('shows the state on the node', function (): void {
        [$cluster, $node] = firewallCluster();
        $cluster->forceFill(['firewall_enforced' => false, 'firewall_error' => 'pve-firewall busy'])->save();

        $this->actingAs(admin())
            ->getJson("/api/admin/nodes/{$node->id}")
            ->assertOk()
            ->assertJsonPath('data.cluster_firewall_enforced', false)
            ->assertJsonPath('data.cluster_firewall_error', 'pve-firewall busy');
    });
});
