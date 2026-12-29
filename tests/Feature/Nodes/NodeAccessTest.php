<?php

use App\Enums\Audit\AuditEvent;
use App\Enums\Node\Network\NodeAccess;
use App\Jobs\Node\ReconcileNodeAccessJob;
use App\Models\AddressBlock;
use App\Models\AddressBlockGroup;
use App\Models\AuditLog;
use App\Models\NetworkInterface;
use App\Models\Node;
use App\Models\Server;
use App\Models\User;
use App\Models\Vlan;
use App\Services\Anchor\GuestNetworkSettings;
use App\Services\Nodes\NodeAccessService;
use App\Services\Servers\CloudinitService;
use App\Services\Servers\ServerNetworkService;
use App\Support\Anchor\AnchorProtocol;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

/**
 * A node with Tailscale, a bridge vmbr1 the admin made and two servers on it. `$this->world` is
 * what Proxmox answers with: when each VM started and each guest itself, and per VMID the
 * nameservers its cloud-init drive was made with (`value`) and those that changed since
 * (`pending`). Anchor's check-in works like its heartbeat: the setting is taken up first and
 * reported the next time.
 */
beforeEach(function (): void {
    $this->node = Node::factory()->withAgent()->create([
        'agent_capabilities' => [AnchorProtocol::PVE_PROXY_CAPABILITY, AnchorProtocol::CHECK_IN_CAPABILITY, GuestNetworkSettings::CAPABILITY],
    ]);
    $this->bridge = NetworkInterface::create(['node_id' => $this->node->id, 'name' => 'vmbr1']);
    [$this->web, $this->mail] = Server::factory()->count(2)->for($this->node)
        ->create(['network_interface_id' => $this->bridge->id, 'smbios_uuid' => FIXTURE_GUEST_UUID])
        ->all();

    $this->world = (object) [
        'start' => now()->subDay()->getTimestamp(),
        'interfaces' => [
            ['iface' => 'vmbr0', 'type' => 'bridge', 'cidr' => '203.0.113.5/24', 'address' => '203.0.113.5', 'gateway' => '203.0.113.1'],
            ['iface' => 'vmbr1', 'type' => 'bridge', 'cidr' => '10.21.0.1/24', 'address' => '10.21.0.1', 'cidr6' => 'fd00:21::1/64'],
            ['iface' => 'eno1', 'type' => 'eth'],
        ],
        'dns' => ['100.100.100.100'],
        'nameservers' => [],
        'startedAt' => [],
        'guestStartedAt' => [],
        'unreadable' => [],
        'taken' => null,
        'refused' => [],
        'checkIns' => 0,
        'sdn' => [],
    ];

    Http::fake(function (Request $request) {
        $world = $this->world;
        $url = strtok($request->url(), '?');
        $vmid = preg_match('#/qemu/(\d+)/#', $url, $matches) ? (int) $matches[1] : null;
        $uptime = fn (int $vmid) => now()->getTimestamp() - ($world->startedAt[$vmid] ?? $world->start);

        return match (true) {
            str_ends_with($url, '/network') => Http::response(['data' => $world->interfaces]),
            str_ends_with($url, '/dns') => Http::response(['data' => collect($world->dns)->mapWithKeys(fn ($ip, $i) => ['dns'.($i + 1) => $ip])]),
            str_contains($url, '/cluster/sdn/') => Http::response(['data' => $world->sdn[Str::after($url, '/cluster/sdn/')] ?? null], isset($world->sdn[Str::after($url, '/cluster/sdn/')]) ? 200 : 403),
            str_ends_with($url, '/cluster/resources') => Http::response(['data' => collect([$this->web, $this->mail])
                ->map(fn (Server $server) => [
                    'id' => "qemu/{$server->vmid}",
                    'type' => 'qemu',
                    'vmid' => $server->vmid,
                    'node' => $this->node->name,
                    'status' => 'running',
                    'uptime' => $uptime($server->vmid),
                ])]),
            str_ends_with($url, '/status/current') => Http::response(['data' => serverStateFixture(['uptime' => $uptime($vmid)])]),
            str_ends_with($url, '/agent/file-read') => isset($world->guestStartedAt[$vmid])
                ? Http::response(['data' => ['content' => (now()->getTimestamp() - $world->guestStartedAt[$vmid]).'.05 1.00']])
                : Http::response(['data' => null, 'message' => 'QEMU guest agent is not running'], 500),
            str_ends_with($url, '/cloudinit') && $request->method() === 'PUT' => (function () use ($world, $vmid) {
                $new = $world->nameservers[$vmid]['pending'] ?? null;

                if ($new !== null) {
                    $world->nameservers[$vmid] = ['value' => $new];
                }

                return Http::response(['data' => null]);
            })(),
            str_ends_with($url, '/cloudinit') => in_array($vmid, $world->unreadable, true)
                ? Http::response(['data' => null], 500)
                : Http::response(['data' => array_filter([
                    ['key' => 'ciuser', 'value' => 'root'],
                    isset($world->nameservers[$vmid]) ? ['key' => 'nameserver', ...$world->nameservers[$vmid]] : null,
                ])]),
            str_ends_with($url, '/config') && $request->method() === 'GET' => Http::response(serverConfigFixture([
                'nameserver' => $world->nameservers[$vmid]['pending'] ?? $world->nameservers[$vmid]['value'] ?? '',
            ])),
            str_ends_with($url, '/config') && $request->method() === 'PUT' => (function () use ($request, $world, $vmid) {
                if (isset($request['nameserver'])) {
                    $world->nameservers[$vmid]['pending'] = $request['nameserver'];
                }

                return Http::response(['data' => null]);
            })(),
            str_ends_with($url, AnchorProtocol::CHECK_IN) => (function () use ($world) {
                $world->checkIns++;
                $this->node->refresh()->update(['agent_guest_networks' => $world->taken === null ? null : [
                    'revision' => $world->taken['revision'], 'refused' => $world->refused, 'allowed' => [], 'error' => null,
                ]]);
                $world->taken = app(GuestNetworkSettings::class)->for($this->node);

                return Http::response(['config' => ['error' => null]]);
            })(),
            default => Http::response(['data' => null], 404),
        };
    });

    $this->actingAs(User::factory()->create(['is_root_admin' => true]));
    $this->url = "/api/admin/nodes/{$this->node->id}/network-interfaces";
});

/** Runs the job the way the scheduler does. */
function checkNodeAccess(Node $node): void
{
    app()->call([new ReconcileNodeAccessJob($node->id), 'handle']);
}

/** Runs the job a request has just dispatched. */
function runNodeAccessJob(): void
{
    app()->call([Queue::pushed(ReconcileNodeAccessJob::class)->last(), 'handle']);
}

describe('what servers can reach', function (): void {
    it('finds the bridges the node routes for', function (): void {
        $uplink = NetworkInterface::create(['node_id' => $this->node->id, 'name' => 'vmbr0']);
        $plain = NetworkInterface::create(['node_id' => $this->node->id, 'name' => 'vmbr2']);
        $this->world->interfaces[] = ['iface' => 'vmbr2', 'type' => 'bridge'];

        $this->getJson("{$this->url}/proxmox")->assertOk();

        expect($this->bridge->refresh()->node_interfaces)->toBe(['vmbr1'])
            // The node's way out is on it, so the internet reaches the node there as well.
            ->and($uplink->refresh()->node_interfaces)->toBe([])
            ->and($plain->refresh()->node_interfaces)->toBe([])
            ->and($this->node->refresh()->network_addresses)->toBe(['10.21.0.1', '203.0.113.5', 'fd00:21::1']);

        $this->getJson($this->url)
            ->assertJsonPath('data.*.node_access.state', ['open', 'none', 'none'])
            ->assertJsonPath('data.0.node_access.can_block', true);
    });

    it('finds the node on a VLAN its servers are on, and on no other', function (): void {
        $trunk = NetworkInterface::create(['node_id' => $this->node->id, 'name' => 'vmbr0', 'is_vlan_aware' => true]);
        Vlan::create(['network_interface_id' => $trunk->id, 'tag' => 10]);
        $this->world->interfaces = [
            ...$this->world->interfaces,
            ['iface' => 'vmbr0.10', 'type' => 'vlan', 'cidr' => '10.10.0.1/24', 'vlan-id' => 10, 'vlan-raw-device' => 'vmbr0'],
            ['iface' => 'vmbr0.50', 'type' => 'vlan', 'cidr' => '10.50.0.1/24', 'vlan-id' => 50, 'vlan-raw-device' => 'vmbr0'],
        ];

        app(NodeAccessService::class)->refresh($this->node);

        expect($trunk->refresh()->node_interfaces)->toBe(['vmbr0.10']);
    });

    it('finds the node on an SDN network the admin made, unless another machine routes it', function (string $zone, array $expected): void {
        $vnet = NetworkInterface::create(['node_id' => $this->node->id, 'name' => 'office']);
        $this->world->sdn = [
            'zones' => [['zone' => 'corp', 'type' => $zone]],
            'vnets' => [['vnet' => 'office', 'zone' => 'corp'], ['vnet' => 'other', 'zone' => 'corp']],
            'vnets/office/subnets' => [['subnet' => 'corp-10.70.0.0-24', 'gateway' => '10.70.0.1']],
        ];

        app(NodeAccessService::class)->refresh($this->node);

        expect($vnet->refresh()->node_interfaces)->toBe($expected)
            ->and(in_array('10.70.0.1', $this->node->refresh()->network_addresses, true))->toBe($expected !== []);
    })->with([
        'simple' => ['simple', ['office']],
        'vlan' => ['vlan', []],
    ]);

    it('names the NAT rule that lets servers into the tailnet', function (): void {
        $rule = '-A POSTROUTING -s 10.21.0.0/24 -j MASQUERADE';
        $this->node->update(['agent_tailnet_exposed' => [['bridge' => 'vmbr1', 'rule' => $rule]]]);

        $this->getJson($this->url)
            ->assertJsonPath('data.0.node_access.state', 'open')
            ->assertJsonPath('data.0.node_access.tailnet_rule', $rule);
    });
});

describe('blocking', function (): void {
    beforeEach(fn () => app(NodeAccessService::class)->refresh($this->node));

    it('blocks a bridge at once and reports that Anchor did it', function (): void {
        $this->putJson("{$this->url}/{$this->bridge->id}/node-access", [
            'is_blocked' => true,
            'allowed_addresses' => ['10.21.0.15'],
        ])->assertOk();
        runNodeAccessJob();

        expect($this->world->taken['networks'])->toBe([
            ['bridge' => 'vmbr1', 'block_node' => true, 'block_tailscale' => true, 'allow' => ['10.21.0.15']],
        ])->and($this->world->checkIns)->toBe(2)
            ->and(AuditLog::query()->forEvent(AuditEvent::ADMIN_NODE_ACCESS_BLOCKED)->sole()->properties->get('name'))->toBe('vmbr1');

        $this->getJson($this->url)
            ->assertJsonPath('data.0.node_access.state', 'blocked')
            ->assertJsonPath('data.0.node_access.allowed_addresses', ['10.21.0.15']);

        $this->putJson("{$this->url}/{$this->bridge->id}/node-access", ['is_blocked' => false])->assertOk();
        runNodeAccessJob();

        expect($this->world->taken['networks'])->toBe([]);
        $this->getJson($this->url)->assertJsonPath('data.0.node_access.state', 'open');
    });

    it('says why Anchor refused it', function (): void {
        $this->world->refused = [['bridge' => 'vmbr1', 'reason' => 'the panel hasn\'t sent this node a request']];

        $this->putJson("{$this->url}/{$this->bridge->id}/node-access", ['is_blocked' => true])->assertOk();
        runNodeAccessJob();

        $this->getJson($this->url)
            ->assertJsonPath('data.0.node_access.state', 'failed')
            ->assertJsonPath('data.0.node_access.error', 'the panel hasn\'t sent this node a request');
    });

    it('shows a block on its way until Anchor confirms it', function (): void {
        $this->putJson("{$this->url}/{$this->bridge->id}/node-access", ['is_blocked' => true])
            ->assertOk()
            ->assertJsonPath('data.node_access.state', 'blocking');
    });

    it('asks for a newer Anchor where it can\'t block', function (): void {
        $this->node->update(['agent_capabilities' => [AnchorProtocol::PVE_PROXY_CAPABILITY]]);

        $this->putJson("{$this->url}/{$this->bridge->id}/node-access", ['is_blocked' => true])
            ->assertConflict()
            ->assertJsonPath('code', 'anchor_too_old');
        $this->getJson($this->url)
            ->assertJsonPath('data.0.node_access.state', 'open')
            ->assertJsonPath('data.0.node_access.can_block', false);
    });

    it('refuses an address that isn\'t one', function (): void {
        $this->putJson("{$this->url}/{$this->bridge->id}/node-access", ['is_blocked' => true, 'allowed_addresses' => ['web-01']])
            ->assertJsonValidationErrors(['allowed_addresses.0' => 'web-01 isn\'t an IP address.']);
    });
});

describe('servers that use the node for DNS', function (): void {
    beforeEach(fn () => app(NodeAccessService::class)->refresh($this->node));

    it('finds those the block would leave without DNS', function (): void {
        // The bridge's own address, and a resolver somewhere in the tailnet.
        $this->world->nameservers = [
            $this->web->vmid => ['value' => '10.21.0.1 1.1.1.1'],
            $this->mail->vmid => ['value' => '100.64.0.9'],
        ];

        $this->getJson("{$this->url}/{$this->bridge->id}/node-access/dns-clients")
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonFragment(['id' => $this->web->id, 'nameservers' => ['10.21.0.1'], 'is_restart_pending' => false])
            ->assertJsonFragment(['id' => $this->mail->id, 'nameservers' => ['100.64.0.9'], 'is_restart_pending' => false]);
    });

    it('leaves out those with none of their own when the node has Tailscale\'s or public ones', function (string $nodeDns): void {
        // Without a setting Proxmox hands out the node's. Anchor answers for Tailscale's.
        $this->world->dns = [$nodeDns];

        $this->getJson("{$this->url}/{$this->bridge->id}/node-access/dns-clients")->assertJsonCount(0, 'data');
    })->with(['100.100.100.100', '185.12.64.1']);

    it('counts those with none of their own when the node\'s resolver is on the node', function (): void {
        $this->world->dns = ['203.0.113.5'];

        $this->getJson("{$this->url}/{$this->bridge->id}/node-access/dns-clients")
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.nameservers', ['203.0.113.5']);
    });

    it('gives them others, and blocks once each has started with them', function (): void {
        $this->world->nameservers = [$this->web->vmid => ['value' => '10.21.0.1']];
        // A minute before, so still with the node.
        $this->world->startedAt[$this->web->vmid] = now()->subMinute()->getTimestamp();

        $this->putJson("{$this->url}/{$this->bridge->id}/node-access", ['is_blocked' => true, 'replace_nameservers' => true])->assertOk();
        runNodeAccessJob();

        // The cloud-init drive is made again at once, and Proxmox forgets what the guest runs with.
        expect($this->world->nameservers[$this->web->vmid])->toBe(['value' => '1.1.1.1 9.9.9.9 2606:4700:4700::1111'])
            ->and($this->world->nameservers)->not->toHaveKey($this->mail->vmid)
            // Nothing is blocked yet, only the bridge's NAT rule fixed.
            ->and($this->world->taken['networks'])->toBe([]);
        $this->getJson($this->url)
            ->assertJsonPath('data.0.node_access.state', 'waiting')
            ->assertJsonPath('data.0.node_access.waiting_servers_count', 1);
        $this->getJson("{$this->url}/{$this->bridge->id}/node-access/dns-clients")
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.nameservers', ['10.21.0.1'])
            ->assertJsonPath('data.0.is_restart_pending', true);

        $this->travel(15)->minutes();
        checkNodeAccess($this->node);
        expect($this->bridge->refresh()->is_node_block_waiting)->toBeTrue();

        $this->travel(15)->minutes();
        $this->world->startedAt[$this->web->vmid] = now()->subMinute()->getTimestamp();
        checkNodeAccess($this->node);

        expect($this->bridge->refresh()->is_node_blocked)->toBeTrue()
            ->and($this->bridge->is_node_block_waiting)->toBeFalse();
        $this->getJson($this->url)->assertJsonPath('data.0.node_access.state', 'blocked');
    });

    it('waits as well for a server whose list of pending changes is missing', function (): void {
        $this->world->nameservers = [$this->web->vmid => ['value' => '10.21.0.1']];

        $this->putJson("{$this->url}/{$this->bridge->id}/node-access", ['is_blocked' => true, 'replace_nameservers' => true])->assertOk();
        runNodeAccessJob();
        $this->web->refresh()->update(['pending_changes' => null]);

        // Asking for it again doesn't forget whom it waits for.
        $this->putJson("{$this->url}/{$this->bridge->id}/node-access", ['is_blocked' => true, 'replace_nameservers' => true])->assertOk();
        runNodeAccessJob();
        expect($this->bridge->refresh()->is_node_block_waiting)->toBeTrue();

        // From inside, which only the guest can tell.
        $this->travel(10)->minutes();
        $this->world->guestStartedAt[$this->web->vmid] = now()->subMinute()->getTimestamp();
        checkNodeAccess($this->node);
        expect($this->bridge->refresh()->is_node_blocked)->toBeTrue();
    });

    it('doesn\'t ask for another restart when a server can\'t be read for a while', function (): void {
        $this->world->nameservers = [$this->web->vmid => ['value' => '10.21.0.1']];
        $this->putJson("{$this->url}/{$this->bridge->id}/node-access", ['is_blocked' => true, 'replace_nameservers' => true])->assertOk();
        runNodeAccessJob();

        $this->travel(10)->minutes();
        $this->world->startedAt[$this->web->vmid] = now()->subMinute()->getTimestamp();
        $this->world->unreadable = [$this->web->vmid, $this->mail->vmid];
        checkNodeAccess($this->node);
        $this->getJson($this->url)->assertJsonPath('data.0.node_access.waiting_servers_count', 2);

        $this->world->unreadable = [];
        checkNodeAccess($this->node);
        expect($this->bridge->refresh()->is_node_blocked)->toBeTrue();
    });

    it('gives a new server on a blocked bridge nameservers it can reach', function (): void {
        $this->bridge->update(['is_node_blocked' => true]);
        $this->node->refresh()->update(['nameservers' => ['10.21.0.1']]);

        expect(app(CloudinitService::class)->defaultNameservers(
            $this->web->refresh(),
            app(ServerNetworkService::class)->getPrimaryAddresses($this->web),
        ))->not->toContain('10.21.0.1');
    });
});

describe('the networks Convoy made', function (): void {
    beforeEach(function (): void {
        // As the upgrade leaves one.
        $this->bridge->update(['name' => 'natnet', 'sdn_zone' => 'natnet', 'is_node_block_waiting' => true]);
        $pool = AddressBlockGroup::factory()->create(['nat_network_id' => $this->bridge->id]);
        AddressBlock::factory()->create(['address_block_group_id' => $pool->id, 'base_ip' => '10.50.0.0', 'gateway' => '10.50.0.1']);
    });

    it('blocks one on an upgrade when no server uses the node for DNS', function (): void {
        checkNodeAccess($this->node);

        expect($this->bridge->refresh()->is_node_blocked)->toBeTrue()
            ->and($this->world->taken['networks'][0]['bridge'])->toBe('natnet')
            // The node's own resolver is Tailscale's, which the servers can't reach from here on.
            ->and($this->world->taken['resolver'])->toBe('1.1.1.1');
    });

    it('leaves one open on an upgrade while a server uses the node for DNS', function (): void {
        $this->world->nameservers = [$this->web->vmid => ['value' => '10.50.0.1']];

        checkNodeAccess($this->node);

        expect($this->bridge->refresh()->is_node_blocked)->toBeFalse()
            // Its settings are the customer's, so they aren't changed unasked.
            ->and($this->world->nameservers[$this->web->vmid])->toBe(['value' => '10.50.0.1']);
        $this->getJson($this->url)
            ->assertJsonPath('data.0.node_access.state', 'waiting')
            ->assertJsonPath('data.0.node_access.waiting_servers_count', 1);

        $this->web->update(['network_interface_id' => null]);
        checkNodeAccess($this->node);

        expect($this->bridge->refresh()->is_node_blocked)->toBeTrue();
    });

    it('waits for the restart of a server that got other nameservers before it was looked at', function (): void {
        $this->world->nameservers = [$this->web->vmid => ['value' => '10.50.0.1']];

        app(CloudinitService::class)->setNameservers($this->web->refresh(), ['9.9.9.9']);
        checkNodeAccess($this->node);

        expect($this->world->nameservers[$this->web->vmid])->toBe(['value' => '9.9.9.9'])
            ->and($this->bridge->refresh()->is_node_block_waiting)->toBeTrue();

        $this->travel(10)->minutes();
        $this->world->startedAt[$this->web->vmid] = now()->subMinute()->getTimestamp();
        checkNodeAccess($this->node);

        expect($this->bridge->refresh()->is_node_blocked)->toBeTrue();
    });

    it('counts from the change, not from when it last looked', function (): void {
        $this->world->nameservers = [$this->web->vmid => ['value' => '10.50.0.1']];
        checkNodeAccess($this->node);

        // A restart with the node's, and only then others.
        $this->travel(5)->minutes();
        $this->world->startedAt[$this->web->vmid] = now()->getTimestamp();
        $this->travel(5)->minutes();
        app(CloudinitService::class)->setNameservers($this->web->refresh(), ['9.9.9.9']);
        $this->travel(5)->minutes();
        checkNodeAccess($this->node);

        expect($this->bridge->refresh()->is_node_block_waiting)->toBeTrue();
    });

    it('waits for an Anchor that can block, and knows by then what the servers run with', function (): void {
        $capabilities = $this->node->agent_capabilities;
        $this->node->update(['agent_capabilities' => [AnchorProtocol::PVE_PROXY_CAPABILITY]]);
        // Changed before the upgrade, which left the cloud-init drive as it was.
        $this->world->nameservers = [$this->web->vmid => ['value' => '10.50.0.1', 'pending' => '9.9.9.9']];

        checkNodeAccess($this->node);

        expect($this->bridge->refresh()->is_node_block_waiting)->toBeTrue();
        $this->getJson($this->url)->assertJsonPath('data.0.node_access.state', NodeAccess::OPEN->value);

        // As a new password does.
        $this->travel(5)->minutes();
        $this->world->nameservers[$this->web->vmid] = ['value' => '9.9.9.9'];
        $this->node->refresh()->update(['agent_capabilities' => $capabilities]);
        checkNodeAccess($this->node);

        expect($this->bridge->refresh()->is_node_block_waiting)->toBeTrue();
    });
});

it('says when separated servers still reach each other by way of the node', function (): void {
    $this->bridge->update(['sdn_zone' => 'vmbr1', 'is_isolated' => true]);
    $path = 'data.0.node_access.is_separation_incomplete';

    $this->getJson($this->url)->assertJsonPath($path, true);

    $this->node->update([
        'agent_capabilities' => [...$this->node->agent_capabilities, GuestNetworkSettings::ISOLATION_CAPABILITY],
    ]);
    checkNodeAccess($this->node->refresh());

    expect($this->world->taken['networks'][0]['isolate_guests'])->toBeTrue();
    $this->getJson($this->url)->assertJsonPath($path, false);

    $this->node->refresh()->update(['agent_guest_networks' => [
        'revision' => $this->world->taken['revision'],
        'refused' => [['bridge' => 'vmbr1', 'reason' => 'this node has no such interface']],
        'allowed' => [],
        'error' => null,
    ]]);
    $this->getJson($this->url)->assertJsonPath($path, true);

    $this->bridge->update(['is_isolated' => false]);
    $this->getJson($this->url)->assertJsonPath($path, false);
});

it('checks every node each quarter of an hour', function (): void {
    $this->artisan('nodes:catch-up')->assertSuccessful();

    Queue::assertPushed(ReconcileNodeAccessJob::class);
});
