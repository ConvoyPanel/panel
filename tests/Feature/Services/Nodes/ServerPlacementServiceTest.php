<?php

use App\Data\Cluster\ServerResourceData;
use App\Enums\Audit\AuditEvent;
use App\Enums\Cluster\ClusterFlagReason;
use App\Enums\Server\ServerFlagReason;
use App\Enums\Server\ServerLifecycle;
use App\Jobs\Server\SyncServerFirewallPoliciesJob;
use App\Models\Address;
use App\Models\AddressBlock;
use App\Models\AddressBlockGroup;
use App\Models\AuditLog;
use App\Models\Cluster;
use App\Models\FirewallPolicy;
use App\Models\NetworkInterface;
use App\Models\Node;
use App\Models\Server;
use App\Services\Nodes\ServerPlacementService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/** One `type=qemu` row as `/cluster/resources` reports it, placement fields only. */
function placementGuest(int $vmid, string $nodeName, array $extra = []): ServerResourceData
{
    return ServerResourceData::fromRaw(array_merge([
        'id' => "qemu/{$vmid}",
        'name' => "vm-{$vmid}",
        'status' => 'running',
        'vmid' => $vmid,
        'node' => $nodeName,
    ], $extra));
}

beforeEach(function (): void {
    // Same trap as NodeStatusPollServiceTest: the array cache outlives the
    // database between tests, so a previous test's per-cluster placement lock
    // would make this test's reconcile a silent no-op.
    Cache::flush();

    $this->cluster = Cluster::factory()->create();
    $this->nodeA = Node::factory()
        ->create(['name' => 'pve1', 'cluster_id' => $this->cluster->id]);
    $this->nodeB = Node::factory()
        ->create(['name' => 'pve2', 'cluster_id' => $this->cluster->id]);

    $this->service = app(ServerPlacementService::class);
});

it('re-homes a server whose guest is reported on another registered member', function (): void {
    $server = Server::factory()->create(['node_id' => $this->nodeA->id, 'vmid' => 150]);

    $this->service->reconcile($this->cluster, collect([placementGuest(150, 'pve2')]));

    expect($server->fresh())
        ->node_id->toBe($this->nodeB->id)
        ->flagged_at->toBeNull();

    expect(AuditLog::query()->where('event', AuditEvent::ADMIN_SERVER_REHOMED)->exists())->toBeTrue();
});

it('gives a server Proxmox moved the firewall policies of its new node', function (): void {
    FirewallPolicy::factory()->create();
    $server = Server::factory()->create(['node_id' => $this->nodeA->id, 'vmid' => 150]);

    $this->service->reconcile($this->cluster, collect([placementGuest(150, 'pve2')]));

    Queue::assertPushed(SyncServerFirewallPoliciesJob::class, fn ($job) => $job->uniqueId() === (string) $server->id);
});

it('leaves a server alone when the guest is on the recorded node or absent', function (): void {
    $inPlace = Server::factory()->create(['node_id' => $this->nodeA->id, 'vmid' => 150]);
    $absent = Server::factory()->create(['node_id' => $this->nodeA->id, 'vmid' => 151]);

    $this->service->reconcile($this->cluster, collect([placementGuest(150, 'pve1')]));

    expect($inPlace->fresh())->node_id->toBe($this->nodeA->id)->flagged_at->toBeNull();
    expect($absent->fresh())->node_id->toBe($this->nodeA->id)->flagged_at->toBeNull();
});

it('moves the interface link to the same-named bridge on the new node', function (): void {
    $bridgeA = NetworkInterface::factory()->create(['node_id' => $this->nodeA->id, 'name' => 'vmbr0']);
    $bridgeB = NetworkInterface::factory()->create(['node_id' => $this->nodeB->id, 'name' => 'vmbr0']);
    $server = Server::factory()->create([
        'node_id' => $this->nodeA->id,
        'network_interface_id' => $bridgeA->id,
        'vmid' => 150,
    ]);

    $this->service->reconcile($this->cluster, collect([placementGuest(150, 'pve2')]));

    expect($server->fresh())
        ->node_id->toBe($this->nodeB->id)
        ->network_interface_id->toBe($bridgeB->id)
        ->flagged_at->toBeNull();
});

it('clears the interface link and flags when the new node has no such bridge', function (): void {
    $bridgeA = NetworkInterface::factory()->create(['node_id' => $this->nodeA->id, 'name' => 'vmbr0']);
    $server = Server::factory()->create([
        'node_id' => $this->nodeA->id,
        'network_interface_id' => $bridgeA->id,
        'vmid' => 150,
    ]);

    $this->service->reconcile($this->cluster, collect([placementGuest(150, 'pve2')]));

    expect($server->fresh())
        ->node_id->toBe($this->nodeB->id)
        ->network_interface_id->toBeNull()
        ->flagged_at->not->toBeNull()
        ->flag_reason->toBe(ServerFlagReason::MISSING_BRIDGE)
        ->flag_properties->toBe(['node' => 'pve2', 'bridge' => 'vmbr0']);
});

it('flags instead of re-homing when the guest is on a member Convoy does not manage', function (): void {
    $server = Server::factory()->create(['node_id' => $this->nodeA->id, 'vmid' => 150]);

    $this->service->reconcile($this->cluster, collect([placementGuest(150, 'pve9')]));

    expect($server->fresh())
        ->node_id->toBe($this->nodeA->id)
        ->flagged_at->not->toBeNull()
        ->flag_reason->toBe(ServerFlagReason::UNREGISTERED_NODE)
        ->flag_properties->toBe(['vmid' => 150, 'node' => 'pve9']);
});

it('waits out a guest that is mid-migration', function (): void {
    $server = Server::factory()->create(['node_id' => $this->nodeA->id, 'vmid' => 150]);

    $this->service->reconcile($this->cluster, collect([
        placementGuest(150, 'pve2', ['lock' => 'migrate']),
    ]));

    expect($server->fresh())->node_id->toBe($this->nodeA->id)->flagged_at->toBeNull();
});

it('flags every holder of an ambiguous vmid instead of guessing which one moved', function (): void {
    $one = Server::factory()->create(['node_id' => $this->nodeA->id, 'vmid' => 150]);
    $other = Server::factory()->create(['node_id' => $this->nodeB->id, 'vmid' => 150]);

    // Reported on a third member, so *both* rows mismatch and neither wins.
    $nodeC = Node::factory()
        ->create(['name' => 'pve3', 'cluster_id' => $this->cluster->id]);

    $this->service->reconcile($this->cluster, collect([placementGuest(150, 'pve3')]));

    expect($one->fresh())->node_id->toBe($this->nodeA->id)->flag_reason->toBe(ServerFlagReason::DUPLICATE_VMID);
    expect($other->fresh())->node_id->toBe($this->nodeB->id)->flag_reason->toBe(ServerFlagReason::DUPLICATE_VMID);
});

it('does nothing for standalone or flagged scopes', function (): void {
    $standalone = Cluster::factory()->standalone()->create();
    $this->nodeA->forceFill(['cluster_id' => $standalone->id])->save();
    $server = Server::factory()->create(['node_id' => $this->nodeA->id, 'vmid' => 150]);

    $this->service->reconcile($standalone, collect([placementGuest(150, 'pve2')]));
    expect($server->fresh())->node_id->toBe($this->nodeA->id);

    $this->nodeA->forceFill(['cluster_id' => $this->cluster->id])->save();
    $this->cluster->forceFill(['flagged_at' => now(), 'flag_reason' => ClusterFlagReason::DISJOINT_MEMBERS])->save();

    $this->service->reconcile($this->cluster->fresh(), collect([placementGuest(150, 'pve2')]));
    expect($server->fresh())->node_id->toBe($this->nodeA->id);
});

it('confirms a stamped identity against the target config before re-homing', function (): void {
    $uuid = 'd9c9d5f0-5c60-4a6e-9c69-000000000001';
    $server = Server::factory()->create([
        'node_id' => $this->nodeA->id,
        'vmid' => 150,
        'smbios_uuid' => $uuid,
    ]);

    Http::fake([
        '*/api2/json/nodes/pve2/qemu/150/config' => Http::response([
            'data' => ['smbios1' => "uuid={$uuid},manufacturer=QW5vbnltb3Vz"],
        ]),
    ]);

    $this->service->reconcile($this->cluster, collect([placementGuest(150, 'pve2')]));

    expect($server->fresh())->node_id->toBe($this->nodeB->id)->flagged_at->toBeNull();
});

it('flags a stamped server whose target guest carries a different identity', function (): void {
    $server = Server::factory()->create([
        'node_id' => $this->nodeA->id,
        'vmid' => 150,
        'smbios_uuid' => 'd9c9d5f0-5c60-4a6e-9c69-000000000001',
    ]);

    Http::fake([
        '*/api2/json/nodes/pve2/qemu/150/config' => Http::response([
            'data' => ['smbios1' => 'uuid=ffffffff-ffff-ffff-ffff-ffffffffffff'],
        ]),
    ]);

    $this->service->reconcile($this->cluster, collect([placementGuest(150, 'pve2')]));

    expect($server->fresh())
        ->node_id->toBe($this->nodeA->id)
        ->flagged_at->not->toBeNull()
        ->flag_reason->toBe(ServerFlagReason::IDENTITY_MISMATCH)
        ->flag_properties->toBe(['vmid' => 150, 'node' => 'pve2']);
});

it('re-homes an unstamped server without asking the target anything', function (): void {
    Http::fake();

    $server = Server::factory()->create(['node_id' => $this->nodeA->id, 'vmid' => 150]);

    $this->service->reconcile($this->cluster, collect([placementGuest(150, 'pve2')]));

    expect($server->fresh())->node_id->toBe($this->nodeB->id);
    Http::assertNothingSent();
});

it('clears a standing flag when a clean re-home resolves it', function (): void {
    $server = Server::factory()->create([
        'node_id' => $this->nodeA->id,
        'vmid' => 150,
        'flagged_at' => now(),
        'flag_reason' => ServerFlagReason::UNREGISTERED_NODE,
        'flag_properties' => ['vmid' => 150, 'node' => 'pve2'],
    ]);

    $this->service->reconcile($this->cluster, collect([placementGuest(150, 'pve2')]));

    expect($server->fresh())
        ->node_id->toBe($this->nodeB->id)
        ->flagged_at->toBeNull()
        ->flag_reason->toBeNull()
        ->flag_properties->toBeNull();
});

it('scopes vmid uniqueness to the cluster for clustered nodes', function (): void {
    Server::factory()->create(['node_id' => $this->nodeA->id, 'vmid' => 150]);

    // Same cluster, different node: taken.
    expect(Server::isUniqueVmId($this->nodeB, 150))->toBeFalse();

    // A standalone node elsewhere only answers for itself.
    $standalone = Cluster::factory()->standalone()->create();
    $lone = Node::factory()
        ->create(['name' => 'solo', 'cluster_id' => $standalone->id]);

    expect(Server::isUniqueVmId($lone, 150))->toBeTrue();
});

/*
|--------------------------------------------------------------------------
| Address reachability on re-home
|--------------------------------------------------------------------------
|
| A bridge name match is what PVE requires; it is not what makes an address
| routable. Reachability is the pool-to-bridge pivot, so re-home re-checks it.
|
*/

/** A server holding one address out of a pool attached to $bridge. */
function serverOnPool(Node $node, NetworkInterface $bridge, AddressBlockGroup $pool, int $vmid = 150): Server
{
    $bridge->addressBlockGroups()->syncWithoutDetaching([$pool->id]);

    $server = Server::factory()->create([
        'node_id' => $node->id,
        'network_interface_id' => $bridge->id,
        'vmid' => $vmid,
    ]);

    Address::factory()
        ->for(AddressBlock::factory()->for($pool, 'addressBlockGroup'))
        ->create(['server_id' => $server->id]);

    return $server;
}

it('keeps the re-home clean when the destination bridge carries the same pool', function (): void {
    $pool = AddressBlockGroup::factory()->create(['name' => 'Public /24']);
    $bridgeA = NetworkInterface::factory()->create(['node_id' => $this->nodeA->id, 'name' => 'vmbr0']);
    $bridgeB = NetworkInterface::factory()->create(['node_id' => $this->nodeB->id, 'name' => 'vmbr0']);
    $bridgeB->addressBlockGroups()->attach($pool->id);

    $server = serverOnPool($this->nodeA, $bridgeA, $pool);

    $this->service->reconcile($this->cluster, collect([placementGuest(150, 'pve2')]));

    expect($server->fresh())
        ->node_id->toBe($this->nodeB->id)
        ->network_interface_id->toBe($bridgeB->id)
        ->flagged_at->toBeNull();
});

it('flags a re-home onto a same-named bridge that carries a different pool', function (): void {
    $pool = AddressBlockGroup::factory()->create(['name' => 'Public /24']);
    $otherPool = AddressBlockGroup::factory()->create(['name' => 'Rack B /24']);

    $bridgeA = NetworkInterface::factory()->create(['node_id' => $this->nodeA->id, 'name' => 'vmbr0']);
    // The bug in one line: vmbr0 exists on pve2 too, and matching on the name
    // alone accepted it even though it fronts a different subnet entirely.
    $bridgeB = NetworkInterface::factory()->create(['node_id' => $this->nodeB->id, 'name' => 'vmbr0']);
    $bridgeB->addressBlockGroups()->attach($otherPool->id);

    $server = serverOnPool($this->nodeA, $bridgeA, $pool);

    $this->service->reconcile($this->cluster, collect([placementGuest(150, 'pve2')]));

    expect($server->fresh())
        ->node_id->toBe($this->nodeB->id)
        ->network_interface_id->toBe($bridgeB->id)
        ->flagged_at->not->toBeNull()
        ->flag_reason->toBe(ServerFlagReason::UNREACHABLE_ADDRESSES)
        ->flag_properties->toBe(['node' => 'pve2', 'bridge' => 'vmbr0', 'pools' => ['Public /24']]);
});

it('flags a re-home onto a same-named bridge with no pools attached at all', function (): void {
    $pool = AddressBlockGroup::factory()->create(['name' => 'Public /24']);
    $bridgeA = NetworkInterface::factory()->create(['node_id' => $this->nodeA->id, 'name' => 'vmbr0']);
    NetworkInterface::factory()->create(['node_id' => $this->nodeB->id, 'name' => 'vmbr0']);

    $server = serverOnPool($this->nodeA, $bridgeA, $pool);

    $this->service->reconcile($this->cluster, collect([placementGuest(150, 'pve2')]));

    expect($server->fresh())
        ->flag_reason->toBe(ServerFlagReason::UNREACHABLE_ADDRESSES)
        ->flag_properties->pools->toBe(['Public /24']);
});

it('names every stranded pool when the server holds addresses from more than one', function (): void {
    $public = AddressBlockGroup::factory()->create(['name' => 'Public /24']);
    $private = AddressBlockGroup::factory()->create(['name' => 'Private /16']);

    $bridgeA = NetworkInterface::factory()->create(['node_id' => $this->nodeA->id, 'name' => 'vmbr0']);
    $bridgeB = NetworkInterface::factory()->create(['node_id' => $this->nodeB->id, 'name' => 'vmbr0']);
    // Only one of the two pools follows.
    $bridgeB->addressBlockGroups()->attach($public->id);

    $server = serverOnPool($this->nodeA, $bridgeA, $public);
    $bridgeA->addressBlockGroups()->attach($private->id);
    Address::factory()
        ->for(AddressBlock::factory()->for($private, 'addressBlockGroup'))
        ->create(['server_id' => $server->id]);

    $this->service->reconcile($this->cluster, collect([placementGuest(150, 'pve2')]));

    expect($server->fresh())
        ->flag_reason->toBe(ServerFlagReason::UNREACHABLE_ADDRESSES)
        ->flag_properties->pools->toBe(['Private /16']);
});

it('re-homes an addressless server onto a bare bridge without flagging', function (): void {
    $bridgeA = NetworkInterface::factory()->create(['node_id' => $this->nodeA->id, 'name' => 'vmbr0']);
    $bridgeB = NetworkInterface::factory()->create(['node_id' => $this->nodeB->id, 'name' => 'vmbr0']);

    $server = Server::factory()->create([
        'node_id' => $this->nodeA->id,
        'network_interface_id' => $bridgeA->id,
        'vmid' => 150,
    ]);

    $this->service->reconcile($this->cluster, collect([placementGuest(150, 'pve2')]));

    expect($server->fresh())
        ->node_id->toBe($this->nodeB->id)
        ->network_interface_id->toBe($bridgeB->id)
        ->flagged_at->toBeNull();
});

/*
|--------------------------------------------------------------------------
| Flags clear themselves
|--------------------------------------------------------------------------
|
| Every placement flag is re-checked on each poll and cleared once its
| condition no longer holds, so none of them waits on a human to click.
|
*/

it('clears a move flag once the guest is back on the recorded node', function (ServerFlagReason $reason): void {
    $server = Server::factory()->create([
        'node_id' => $this->nodeA->id,
        'vmid' => 150,
        'flagged_at' => now(),
        'flag_reason' => $reason,
        'flag_properties' => ['vmid' => 150, 'node' => 'pve9'],
    ]);

    $this->service->reconcile($this->cluster, collect([placementGuest(150, 'pve1')]));

    expect($server->fresh())->node_id->toBe($this->nodeA->id)->flagged_at->toBeNull()->flag_reason->toBeNull();
})->with([
    ServerFlagReason::DUPLICATE_VMID,
    ServerFlagReason::UNREGISTERED_NODE,
]);

it('clears an identity flag only once the recorded node has the server\'s own guest', function (string $uuid, bool $isCleared): void {
    $server = Server::factory()->create([
        'node_id' => $this->nodeA->id,
        'vmid' => 150,
        'hostname' => 'web1.example.com',
        'smbios_uuid' => 'd9c9d5f0-5c60-4a6e-9c69-000000000001',
        'flagged_at' => now(),
        'flag_reason' => ServerFlagReason::IDENTITY_MISMATCH,
        'flag_properties' => ['vmid' => 150, 'node' => 'pve9'],
    ]);
    Http::fake(['*/api2/json/nodes/pve1/qemu/150/config' => Http::response(['data' => ['name' => 'db', 'smbios1' => "uuid={$uuid}"]])]);

    // Whichever member's poll sees the guest back, and then the poll of the node it is on.
    $this->service->reconcile($this->cluster, collect([placementGuest(150, 'pve1')]));
    $this->service->recheckIdentities($this->nodeB);
    $this->service->recheckIdentities($this->nodeA);

    expect($server->fresh())
        ->node_id->toBe($this->nodeA->id)
        ->flag_reason->toBe($isCleared ? null : ServerFlagReason::IDENTITY_MISMATCH)
        ->flag_properties->toBe($isCleared ? null : ['vmid' => 150, 'node' => 'pve1']);
})->with([
    'its own' => ['d9c9d5f0-5c60-4a6e-9c69-000000000001', true],
    'another guest' => ['ffffffff-ffff-ffff-ffff-ffffffffffff', false],
]);

it('clears a duplicate VMID flag once the duplicate row is gone', function (): void {
    $one = Server::factory()->create(['node_id' => $this->nodeA->id, 'vmid' => 150]);
    $stale = Server::factory()->create(['node_id' => $this->nodeA->id, 'vmid' => 150]);

    $this->service->reconcile($this->cluster, collect([placementGuest(150, 'pve2')]));
    expect($one->fresh()->flag_reason)->toBe(ServerFlagReason::DUPLICATE_VMID);

    $stale->delete();
    Cache::flush();
    $this->service->reconcile($this->cluster, collect([placementGuest(150, 'pve2')]));

    expect($one->fresh())->node_id->toBe($this->nodeB->id)->flagged_at->toBeNull();
});

it('keeps the first flag time while the same condition stands', function (): void {
    $server = Server::factory()->create(['node_id' => $this->nodeA->id, 'vmid' => 150]);

    $this->service->reconcile($this->cluster, collect([placementGuest(150, 'pve9')]));
    $first = $server->fresh()->flagged_at;

    $this->travel(5)->minutes();
    Cache::flush();
    $this->service->reconcile($this->cluster, collect([placementGuest(150, 'pve9')]));

    expect($server->fresh()->flagged_at->equalTo($first))->toBeTrue();
});

it('links the bridge and clears a missing bridge flag once the node has it', function (): void {
    $bridgeA = NetworkInterface::factory()->create(['node_id' => $this->nodeA->id, 'name' => 'vmbr1']);
    $server = Server::factory()->create([
        'node_id' => $this->nodeA->id,
        'network_interface_id' => $bridgeA->id,
        'vmid' => 150,
    ]);

    $this->service->reconcile($this->cluster, collect([placementGuest(150, 'pve2')]));
    expect($server->fresh()->flag_reason)->toBe(ServerFlagReason::MISSING_BRIDGE);

    // Still missing: the flag stands.
    Cache::flush();
    $this->service->reconcile($this->cluster, collect([placementGuest(150, 'pve2')]));
    expect($server->fresh()->flag_reason)->toBe(ServerFlagReason::MISSING_BRIDGE);

    $bridgeB = NetworkInterface::factory()->create(['node_id' => $this->nodeB->id, 'name' => 'vmbr1']);
    Cache::flush();
    $this->service->reconcile($this->cluster, collect([placementGuest(150, 'pve2')]));

    expect($server->fresh())
        ->network_interface_id->toBe($bridgeB->id)
        ->flagged_at->toBeNull();
});

it('swaps a missing bridge flag for an unreachable one when the new bridge lacks the pool', function (): void {
    $pool = AddressBlockGroup::factory()->create(['name' => 'Public /24']);
    $bridgeA = NetworkInterface::factory()->create(['node_id' => $this->nodeA->id, 'name' => 'vmbr1']);
    $server = serverOnPool($this->nodeA, $bridgeA, $pool);

    $this->service->reconcile($this->cluster, collect([placementGuest(150, 'pve2')]));
    expect($server->fresh()->flag_reason)->toBe(ServerFlagReason::MISSING_BRIDGE);

    NetworkInterface::factory()->create(['node_id' => $this->nodeB->id, 'name' => 'vmbr1']);
    Cache::flush();
    $this->service->reconcile($this->cluster, collect([placementGuest(150, 'pve2')]));

    expect($server->fresh())
        ->flag_reason->toBe(ServerFlagReason::UNREACHABLE_ADDRESSES)
        ->flag_properties->toBe(['node' => 'pve2', 'bridge' => 'vmbr1', 'pools' => ['Public /24']]);
});

it('clears an unreachable addresses flag once the pool is attached to the bridge', function (): void {
    $pool = AddressBlockGroup::factory()->create(['name' => 'Public /24']);
    $bridgeA = NetworkInterface::factory()->create(['node_id' => $this->nodeA->id, 'name' => 'vmbr0']);
    $bridgeB = NetworkInterface::factory()->create(['node_id' => $this->nodeB->id, 'name' => 'vmbr0']);
    $server = serverOnPool($this->nodeA, $bridgeA, $pool);

    $this->service->reconcile($this->cluster, collect([placementGuest(150, 'pve2')]));
    expect($server->fresh()->flag_reason)->toBe(ServerFlagReason::UNREACHABLE_ADDRESSES);

    $bridgeB->addressBlockGroups()->attach($pool->id);
    Cache::flush();
    $this->service->reconcile($this->cluster, collect([placementGuest(150, 'pve2')]));

    expect($server->fresh())->flagged_at->toBeNull();
});

it('keeps the flag about a copy left on a migration source through a clean re-home', function (): void {
    $server = Server::factory()->create(['node_id' => $this->nodeA->id, 'vmid' => 150]);
    $server->raiseFlag(ServerFlagReason::MIGRATION_SOURCE_UNCONFIRMED, [
        'node' => 'pve0', 'node_id' => Node::factory()->create(['name' => 'pve0'])->id, 'vmid' => 140,
    ]);

    // HA moves the guest; the re-home is clean, but it says nothing about the
    // copy on pve0.
    $this->service->reconcile($this->cluster, collect([placementGuest(150, 'pve2')]));

    expect($server->fresh())
        ->node_id->toBe($this->nodeB->id)
        ->flag_reason->toBe(ServerFlagReason::MIGRATION_SOURCE_UNCONFIRMED);

    // Nor does the guest being where the row says on the next poll.
    $this->service->reconcile($this->cluster, collect([placementGuest(150, 'pve2')]));

    expect($server->fresh()->flag_reason)->toBe(ServerFlagReason::MIGRATION_SOURCE_UNCONFIRMED);
});

describe('a VM that is gone', function (): void {
    beforeEach(function (): void {
        $this->alone = Node::factory()->create(['name' => 'solo', 'cluster_id' => Cluster::factory()->standalone()->create()->id]);
        $this->server = Server::factory()->create([
            'node_id' => $this->alone->id,
            'vmid' => 122,
            'smbios_uuid' => '8d5d6c0a-4b1f-4e0e-9a53-3b1f0f2b7c11',
        ]);
        $this->config = null;
        Http::fake(['*/qemu/122/config' => fn () => $this->config === null
            ? Http::response(['message' => "Configuration file 'nodes/solo/qemu-server/122.conf' does not exist"], 500)
            : Http::response(['data' => $this->config])]);
    });

    it('flags the server when its node answers without the VM', function (): void {
        // Another node's 122 isn't this server's.
        $this->service->settleMissingGuests($this->alone, $this->alone->cluster, collect([placementGuest(122, 'pve1')]));

        expect($this->server->fresh())
            ->flag_reason->toBe(ServerFlagReason::GUEST_MISSING)
            ->flag_properties->toBe(['vmid' => 122, 'node' => 'solo'])
            // Applying its settings is part of the rebuild that brings it back.
            ->placementInDoubt()->toBeFalse();
    });

    it("doesn't flag a server its node still has a config for", function (): void {
        $this->config = ['smbios1' => 'uuid=8d5d6c0a-4b1f-4e0e-9a53-3b1f0f2b7c11'];

        $this->service->settleMissingGuests($this->alone, $this->alone->cluster, collect());

        expect($this->server->fresh()->flagged_at)->toBeNull();
    });

    it("leaves a server alone that isn't supposed to have a VM right now", function (ServerLifecycle $lifecycle): void {
        $this->server->update(['lifecycle' => $lifecycle]);

        $this->service->settleMissingGuests($this->alone, $this->alone->cluster, collect());

        expect($this->server->fresh()->flagged_at)->toBeNull();
        Http::assertNothingSent();
    })->with([ServerLifecycle::INSTALLING, ServerLifecycle::RESTORING_BACKUP, ServerLifecycle::MIGRATING, ServerLifecycle::DELETING]);

    it('clears the flag once the VM is back, and says when it is another one', function (string $uuid, ?ServerFlagReason $flag): void {
        $this->server->raiseFlag(ServerFlagReason::GUEST_MISSING, ['vmid' => 122, 'node' => 'solo']);
        $this->config = ['smbios1' => "uuid={$uuid}", 'name' => 'other'];

        $this->service->settleMissingGuests($this->alone, $this->alone->cluster, collect([placementGuest(122, 'solo')]));

        expect($this->server->fresh()->flag_reason)->toBe($flag);
    })->with([
        'restored' => ['8d5d6c0a-4b1f-4e0e-9a53-3b1f0f2b7c11', null],
        'a new VM' => ['11111111-1111-4111-8111-111111111111', ServerFlagReason::IDENTITY_MISMATCH],
    ]);

    it('clears the flag when the VM turns up on another member of the cluster', function (): void {
        $server = Server::factory()->create(['node_id' => $this->nodeA->id, 'vmid' => 150]);
        $server->raiseFlag(ServerFlagReason::GUEST_MISSING, ['vmid' => 150, 'node' => 'pve1']);

        $this->service->reconcile($this->cluster, collect([placementGuest(150, 'pve2')]));

        expect($server->fresh())->node_id->toBe($this->nodeB->id)->flagged_at->toBeNull();
    });
});
