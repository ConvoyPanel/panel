<?php

use App\Data\Admin\Overview\NodeResourceSnapshotData;
use App\Enums\Audit\AuditEvent;
use App\Enums\Cluster\ClusterFlagReason;
use App\Enums\Node\ConnectionErrorCode;
use App\Enums\Node\NodeStatus;
use App\Enums\Server\PowerState;
use App\Enums\Server\ServerFlagReason;
use App\Models\AuditLog;
use App\Models\Backup;
use App\Models\Cluster;
use App\Models\NetworkInterface;
use App\Models\Node;
use App\Models\Server;
use App\Models\ServerDisk;
use App\Models\Storage;
use App\Models\StorageToNode;
use App\Models\SystemActor;
use App\Models\User;
use App\Rules\NetworkInterfaceExistsOnNode;
use App\Services\Nodes\GuestStateCache;
use App\Services\Nodes\NodeResourceSnapshotCache;
use App\Services\Nodes\NodeStatusPollService;
use App\Services\Nodes\StorageCapacityService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Lcobucci\JWT\Encoding\JoseEncoder;
use Lcobucci\JWT\Signer\Hmac\Sha256;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Token\Parser;
use Lcobucci\JWT\Validation\Constraint\SignedWith;
use Lcobucci\JWT\Validation\Validator as TokenValidator;

/** A standalone host: `/cluster/status` lists members but carries no `type=cluster` row. */
const STANDALONE_STATUS = [['type' => 'node', 'name' => 'pve', 'local' => 1, 'online' => 1]];

beforeEach(function (): void {
    // The array cache is not torn down between tests, but the database is --
    // so node ids restart and a previous test's `node:1:vm-states` is still
    // sitting there under the new node's key. Without this flush, a test that
    // never polls anything reads the last test's guests.
    Cache::flush();

    $this->node = Node::factory()->create();
    $this->service = app(NodeStatusPollService::class);

    /*
     * Http::fake merges stubs and the first registered match wins, so a later
     * call cannot replace this one. The stub reads the property instead, and a
     * test that wants a clustered host just assigns to it.
     */
    $this->clusterStatus = STANDALONE_STATUS;
    Http::fake([
        '*/api2/json/cluster/status' => function () {
            // `false` means "this endpoint is down"; anything else is a body.
            if ($this->clusterStatus === false) {
                throw new ConnectionException('refused');
            }

            return Http::response(['data' => $this->clusterStatus], 200);
        },
    ]);

    // The cluster CA fingerprint, fetched only when identity is in question.
    // `false` means "this endpoint is down", as above.
    $this->caFingerprint = 'DE:FA:00';
    Http::fake([
        '*/api2/json/nodes/*/certificates/info' => function () {
            if ($this->caFingerprint === false) {
                throw new ConnectionException('refused');
            }

            return Http::response(['data' => [
                ['filename' => 'pve-ssl.pem', 'fingerprint' => '55:1e'],
                ['filename' => 'pve-root-ca.pem', 'fingerprint' => $this->caFingerprint],
            ]], 200);
        },
    ]);
});

/** A clustered host's /cluster/status: the cluster row plus one row per member. */
function clusteredStatus(string $name, array $members): array
{
    return [
        ['type' => 'cluster', 'name' => $name, 'nodes' => count($members), 'quorate' => 1],
        ...array_map(
            fn (string $member) => ['type' => 'node', 'name' => $member, 'online' => 1],
            $members,
        ),
    ];
}

/** The (storage, node) link, where the per-node figures now live. */
function linkFor(Node $node, Storage $storage): ?StorageToNode
{
    return StorageToNode::query()
        ->where('storage_id', $storage->id)
        ->where('node_id', $node->id)
        ->first();
}

/** One `type=qemu` row as /cluster/resources returns it. */
function guestRow(int $vmid, string $status, string $nodeName): array
{
    return [
        'type' => 'qemu',
        'id' => "qemu/{$vmid}",
        'name' => "vm-{$vmid}",
        'status' => $status,
        'vmid' => $vmid,
        'node' => $nodeName,
        'maxcpu' => 2,
        'cpu' => 0.1,
        'maxmem' => 2048,
        'mem' => 1024,
        'maxdisk' => 100,
        'disk' => 50,
        'uptime' => 10,
    ];
}

/** One `type=storage` row as /cluster/resources returns it. */
function storageRow(
    string $name,
    string $nodeName,
    int $used = 0,
    int $total = 0,
    string $status = 'available',
    bool $shared = false,
    ?string $pluginType = 'dir',
    ?string $content = 'images,rootdir',
): array {
    return [
        'type' => 'storage',
        'id' => "storage/{$nodeName}/{$name}",
        'storage' => $name,
        'node' => $nodeName,
        'status' => $status,
        'shared' => $shared,
        'disk' => $used,
        'maxdisk' => $total,
        'plugintype' => $pluginType,
        'content' => $content,
    ];
}

/**
 * A /cluster/resources body. The node/storage rows are included because the
 * real endpoint returns them and the poller has to tolerate them.
 */
function pollStatusPayload(array $guests = [], array $nodes = [], array $storages = []): array
{
    return [
        ...($nodes ?: [['type' => 'node', 'id' => 'node/pve', 'node' => 'pve', 'status' => 'online']]),
        ...($storages ?: [['type' => 'storage', 'id' => 'storage/pve/local', 'node' => 'pve', 'status' => 'available']]),
        ...$guests,
    ];
}

function nodeResourceRow(string $nodeName, array $overrides = []): array
{
    return [
        'type' => 'node',
        'id' => "node/{$nodeName}",
        'node' => $nodeName,
        'status' => 'online',
        'maxcpu' => 16,
        'cpu' => 0.25,
        'maxmem' => 16 * 1024 * 1024 * 1024,
        'mem' => 4 * 1024 * 1024 * 1024,
        'maxdisk' => 256 * 1024 * 1024 * 1024,
        'disk' => 64 * 1024 * 1024 * 1024,
        'uptime' => 86400,
        ...$overrides,
    ];
}

it('records a reachable node as online', function (): void {
    Http::fake(['*/api2/json/cluster/resources' => Http::response(['data' => pollStatusPayload()], 200)]);

    expect($this->service->handle($this->node))->toBe(NodeStatus::ONLINE);

    $this->node->refresh();
    expect($this->node->status)->toBe(NodeStatus::ONLINE)
        ->and($this->node->status_code)->toBeNull()
        ->and($this->node->last_seen_at)->not->toBeNull()
        ->and($this->node->consecutive_failures)->toBe(0);
});

it('records why an unreachable node failed', function (): void {
    Http::fake(['*/api2/json/cluster/resources' => fn () => throw new ConnectionException(
        'cURL error 60: SSL certificate problem: unable to get local issuer certificate',
    )]);

    expect($this->service->handle($this->node))->toBe(NodeStatus::UNREACHABLE);

    $this->node->refresh();
    expect($this->node->status)->toBe(NodeStatus::UNREACHABLE)
        ->and($this->node->status_code)->toBe(ConnectionErrorCode::TLS_ERROR)
        ->and($this->node->status_message)->toContain('SSL certificate problem');
});

it('files a 401 from Proxmox through Anchor under Anchor\'s token, whatever it says', function (string $reason): void {
    // After a node joins a cluster, the cluster's token.cfg replaces its own and
    // Proxmox answers every call Anchor forwards with a 401. The wording didn't
    // match anything the panel knew, so the node page said it didn't recognize
    // the failure.
    Http::fake(['*/api2/json/cluster/resources' => Http::response(
        ['data' => null],
        401,
        ['Proxmox-Reason' => $reason],
    )]);

    expect($this->service->handle($this->node))->toBe(NodeStatus::UNREACHABLE);

    expect($this->node->refresh()->status_code)->toBe(ConnectionErrorCode::ANCHOR_TOKEN_REJECTED);
})->with([
    'authentication failure',
    // The words the message is classified by still mean Anchor's token here.
    "no such token 'convoy' for user 'convoy@pve'",
]);

it('leaves a 401 from Anchor itself under the agent', function (): void {
    // Anchor refusing the panel's own token is an enrollment problem with the
    // agent, not Proxmox refusing Anchor. It carries no Proxmox reason header.
    Http::fake(['*/api2/json/cluster/resources' => Http::response(
        ['error' => 'session is not valid for this Anchor installation'],
        401,
    )]);

    $this->service->handle($this->node);

    expect($this->node->refresh()->status_code)->toBe(ConnectionErrorCode::AGENT_UNAVAILABLE);
});

it('uses the secret of the last enrollment once Anchor refuses the one before', function (bool $enrolledAgain): void {
    // Its heartbeats would have said so, but don't have to get through.
    $new = str_repeat('n', 64);
    $old = $this->node->agent_secret;
    $this->node->update(['agent_pending_secret' => $new]);

    Http::fake(['*/api2/json/cluster/resources' => function (Request $request) use ($new, $enrolledAgain) {
        $token = Str::after($request->header('Authorization')[0], 'Bearer ');
        $isNew = (new TokenValidator)->validate((new Parser(new JoseEncoder))->parse($token), new SignedWith(new Sha256, InMemory::plainText($new)));

        return $isNew === $enrolledAgain
            ? Http::response(['data' => pollStatusPayload()])
            : Http::response(['error' => 'session is not valid for this Anchor installation'], 401);
    }]);

    expect($this->service->handle($this->node))->toBe(NodeStatus::ONLINE)
        ->and($this->node->refresh()->agent_secret)->toBe($enrolledAgain ? $new : $old)
        ->and($this->node->agent_pending_secret)->toBe($enrolledAgain ? null : $new);
})->with(['it runs with the new one' => true, 'the enrollment failed' => false]);

it('counts consecutive failures and resets them on recovery', function (): void {
    // Slice 3 debounces alerting on this counter, so a flap must not reset it
    // and a recovery must. `Http::fake` merges stubs rather than replacing them,
    // so the node's health is flipped through a closure instead.
    $reachable = false;
    Http::fake(['*/api2/json/cluster/resources' => function () use (&$reachable) {
        if (! $reachable) {
            throw new ConnectionException('Connection refused');
        }

        return Http::response(['data' => pollStatusPayload()], 200);
    }]);

    $this->service->handle($this->node);
    $this->service->handle($this->node->refresh());
    expect($this->node->refresh()->consecutive_failures)->toBe(2);

    $reachable = true;
    $this->service->handle($this->node->refresh());

    expect($this->node->refresh()->consecutive_failures)->toBe(0)
        ->and($this->node->status)->toBe(NodeStatus::ONLINE);
});

it('records once that a node is gone, at the second failed poll, and once that it is back', function (): void {
    $reachable = false;
    Http::fake(['*/api2/json/cluster/resources' => function () use (&$reachable) {
        if (! $reachable) {
            throw new ConnectionException('Connection refused');
        }

        return Http::response(['data' => pollStatusPayload()], 200);
    }]);
    $poll = function (bool $answers) use (&$reachable): void {
        $reachable = $answers;
        $this->service->handle($this->node->refresh());
    };
    $recorded = fn () => AuditLog::query()
        ->whereIn('event', [AuditEvent::ADMIN_NODE_UNREACHABLE, AuditEvent::ADMIN_NODE_RECOVERED])
        ->orderBy('id')
        ->get();

    // One slow answer says nothing.
    $poll(false);
    $poll(true);
    expect($recorded())->toBeEmpty();

    foreach ([false, false, false, true, true] as $answers) {
        $poll($answers);
    }

    expect($recorded()->pluck('event')->all())->toBe([AuditEvent::ADMIN_NODE_UNREACHABLE, AuditEvent::ADMIN_NODE_RECOVERED])
        ->and($recorded()[0]->properties->all())->toBe([
            'name' => $this->node->display_name,
            'code' => ConnectionErrorCode::CONNECTION_REFUSED->value,
            'message' => 'Connection refused',
        ])
        ->and($recorded()[0]->subject->is($this->node))->toBeTrue()
        ->and($recorded()->map->actor->every(fn ($actor) => $actor->is(SystemActor::instance())))->toBeTrue();
});

it('keeps last_seen_at pointing at the last successful contact', function (): void {
    $reachable = true;
    Http::fake(['*/api2/json/cluster/resources' => function () use (&$reachable) {
        if (! $reachable) {
            throw new ConnectionException('Connection refused');
        }

        return Http::response(['data' => pollStatusPayload()], 200);
    }]);

    $this->service->handle($this->node);
    $seenAt = $this->node->refresh()->last_seen_at;

    $this->travel(10)->minutes();

    $reachable = false;
    $this->service->handle($this->node->refresh());

    // A failed check must not advance it -- staleness is measured from the last
    // time the node actually answered.
    expect($this->node->refresh()->last_seen_at->timestamp)->toBe($seenAt->timestamp)
        ->and($this->node->status_checked_at->timestamp)->toBeGreaterThan($seenAt->timestamp);
});

it('degrades a remembered status to unknown once it goes stale', function (): void {
    Http::fake(['*/api2/json/cluster/resources' => Http::response(['data' => pollStatusPayload()], 200)]);
    $this->service->handle($this->node);

    expect($this->node->refresh()->currentStatus())->toBe(NodeStatus::ONLINE);

    // Nothing polled since -- the scheduler or the queue has stopped. Reporting
    // the remembered `online` here would be reporting the past as the present.
    $this->travel(Node::STATUS_TTL_MINUTES + 1)->minutes();

    expect($this->node->refresh()->currentStatus())->toBe(NodeStatus::UNKNOWN)
        ->and($this->node->status)->toBe(NodeStatus::ONLINE);
});

it('reads unknown before it has ever been polled', function (): void {
    expect($this->node->currentStatus())->toBe(NodeStatus::UNKNOWN);
});

it('records each guest power state from the same response', function (): void {
    Http::fake(['*/api2/json/cluster/resources' => Http::response(['data' => pollStatusPayload([
        guestRow(100, 'running', $this->node->name),
        guestRow(101, 'stopped', $this->node->name),
    ])], 200)]);

    $this->service->handle($this->node);

    expect(app(GuestStateCache::class)->for($this->node))
        ->toBe([100 => 'running', 101 => 'stopped']);
});

it('records current resources for this node from the same response', function (): void {
    Http::fake(['*/api2/json/cluster/resources' => Http::response(['data' => pollStatusPayload(
        guests: [],
        nodes: [
            nodeResourceRow('some-other-node', ['cpu' => 0.9]),
            nodeResourceRow($this->node->name),
        ],
    )], 200)]);

    $this->service->handle($this->node);

    $snapshot = app(NodeResourceSnapshotCache::class)->for($this->node);

    expect($snapshot)->toBeInstanceOf(NodeResourceSnapshotData::class)
        ->and($snapshot->cpu->count)->toBe(16)
        ->and($snapshot->cpu->percent)->toBe(25.0)
        ->and($snapshot->memory->used)->toBe(4 * 1024 * 1024 * 1024)
        ->and($snapshot->memory->percent)->toBe(25.0)
        ->and($snapshot->disk->used)->toBe(64 * 1024 * 1024 * 1024)
        ->and($snapshot->disk->percent)->toBe(25.0)
        ->and($snapshot->uptimeInSeconds)->toBe(86400);
});

it('records every datastore on this node, fullest first', function (): void {
    Http::fake(['*/api2/json/cluster/resources' => Http::response(['data' => pollStatusPayload(
        nodes: [nodeResourceRow($this->node->name)],
        storages: [
            storageRow('local', $this->node->name, used: 10, total: 100),
            storageRow('local-lvm', $this->node->name, used: 90, total: 100),
            storageRow('nfs-backups', $this->node->name, used: 50, total: 100, shared: true),
        ],
    )], 200)]);

    $this->service->handle($this->node);

    $datastores = app(NodeResourceSnapshotCache::class)->for($this->node)->datastores;

    // Sorted by fullness, not by the order PVE happened to list them: the store
    // about to run out is the one worth reading first.
    expect($datastores)->toHaveCount(3)
        ->and(array_map(fn ($datastore) => $datastore->name, $datastores->items()))
        ->toBe(['local-lvm', 'nfs-backups', 'local'])
        ->and($datastores[0]->usage->percent)->toBe(90.0)
        ->and($datastores[0]->usage->used)->toBe(90)
        ->and($datastores[0]->usage->total)->toBe(100)
        ->and($datastores[0]->online)->toBeTrue()
        ->and($datastores[1]->shared)->toBeTrue()
        ->and($datastores[2]->shared)->toBeFalse();
});

it('ignores datastores belonging to another node in the cluster', function (): void {
    // Same trap as the guest map: /cluster/resources answers for every member,
    // and a shared store is reported once per node that mounts it. Unfiltered,
    // a neighbor's datastores are attributed to this node.
    Http::fake(['*/api2/json/cluster/resources' => Http::response(['data' => pollStatusPayload(
        nodes: [nodeResourceRow($this->node->name)],
        storages: [
            storageRow('mine', $this->node->name, used: 1, total: 10),
            storageRow('theirs', 'some-other-node', used: 9, total: 10),
        ],
    )], 200)]);

    $this->service->handle($this->node);

    expect(array_map(
        fn ($datastore) => $datastore->name,
        app(NodeResourceSnapshotCache::class)->for($this->node)->datastores->items(),
    ))->toBe(['mine']);
});

it('sums the datastores into one storage figure for the dashboard', function (): void {
    Http::fake(['*/api2/json/cluster/resources' => Http::response(['data' => pollStatusPayload(
        nodes: [nodeResourceRow($this->node->name)],
        storages: [
            storageRow('local', $this->node->name, used: 10, total: 100),
            storageRow('local-lvm', $this->node->name, used: 40, total: 100),
            // Excluded from the sum: it reports zeroes because it is unmounted,
            // and counting it would deflate the percentage of everything else.
            storageRow('nfs-dead', $this->node->name, status: 'unknown'),
        ],
    )], 200)]);

    $this->service->handle($this->node);

    $snapshot = app(NodeResourceSnapshotCache::class)->for($this->node);

    expect($snapshot->storage->used)->toBe(50)
        ->and($snapshot->storage->total)->toBe(200)
        ->and($snapshot->storage->percent)->toBe(25.0)
        ->and($snapshot->datastoreCount)->toBe(3)
        ->and($snapshot->unreadableDatastores)->toBe(1);
});

it('says since when a storage is offline, on the storage pages and the dashboard', function (): void {
    $storage = Storage::factory()->create(['name' => 'nas', 'pve_content' => 'images', 'cluster_id' => $this->node->cluster_id]);
    $this->node->storages()->attach($storage);
    $server = Server::factory()->create(['node_id' => $this->node->id, 'storage_id' => $storage->id]);
    ServerDisk::factory()->create(['server_id' => $server->id, 'storage_id' => $storage->id]);
    $status = 'available';
    Http::fake(['*/api2/json/cluster/resources' => function () use (&$status) {
        return Http::response(['data' => pollStatusPayload(
            nodes: [nodeResourceRow($this->node->name)],
            storages: [storageRow('nas', $this->node->name, used: 10, total: 100, status: $status)],
        )]);
    }, "*/qemu/{$server->vmid}/config" => Http::response(['data' => ['name' => $server->hostname]])]);
    $this->actingAs(User::factory()->create(['is_root_admin' => true]));
    $poll = function (string $next) use (&$status): void {
        $status = $next;
        $this->travel(1)->minutes();
        $this->service->handle($this->node->refresh());
    };

    $poll('available');
    $this->getJson('/api/admin/storages')->assertJsonPath('data.0.offline_on', [])->assertJsonPath('data.0.online', true);
    $this->getJson('/api/admin/overview')->assertJsonPath('data.offline_storages', []);

    $poll('unknown');
    $since = linkFor($this->node, $storage)->offline_since;
    $poll('unknown');

    expect(linkFor($this->node, $storage)->offline_since->equalTo($since))->toBeTrue();
    foreach (['/api/admin/storages', "/api/admin/nodes/{$this->node->id}/storages"] as $list) {
        $this->getJson($list)->assertJsonPath('data.0.offline_on.0.id', $this->node->id)->assertJsonPath('data.0.online', false);
    }
    $this->getJson('/api/admin/overview')
        ->assertJsonPath('data.offline_storages.0.name', $storage->display_name ?? 'nas')
        ->assertJsonPath('data.offline_storages.0.nodes', [$this->node->display_name])
        ->assertJsonPath('data.offline_storages.0.servers', 1);

    $poll('available');
    expect(linkFor($this->node, $storage)->offline_since)->toBeNull();
});

it('calls a shared storage offline on the nodes that can\'t read it, and in the whole when none can', function (): void {
    $storage = Storage::factory()->create(['pve_content' => 'images', 'is_pve_shared' => true]);
    $other = Node::factory()->create();
    foreach ([[$this->node, now()], [$other, null]] as [$node, $offlineSince]) {
        $node->storages()->attach($storage, [
            'discovered_total' => 100, 'discovered_used' => 10, 'discovered_at' => now(), 'offline_since' => $offlineSince,
        ]);
    }
    $this->actingAs(User::factory()->create(['is_root_admin' => true]));
    $isOnline = fn (string $list) => $this->getJson("/api/admin/{$list}")->json('data.0.online');

    expect($isOnline("nodes/{$this->node->id}/storages"))->toBeFalse()
        ->and($isOnline("nodes/{$other->id}/storages"))->toBeTrue()
        ->and($isOnline('storages'))->toBeTrue();

    $other->storages()->updateExistingPivot($storage->id, ['offline_since' => now()]);

    expect($isOnline('storages'))->toBeFalse();
});

it('reports zero storage rather than dividing by zero when nothing is readable', function (): void {
    Http::fake(['*/api2/json/cluster/resources' => Http::response(['data' => pollStatusPayload(
        nodes: [nodeResourceRow($this->node->name)],
        storages: [storageRow('nfs-dead', $this->node->name, status: 'unknown')],
    )], 200)]);

    $this->service->handle($this->node);

    $snapshot = app(NodeResourceSnapshotCache::class)->for($this->node);

    expect($snapshot->storage->total)->toBe(0)
        ->and($snapshot->storage->percent)->toBe(0.0)
        ->and($snapshot->unreadableDatastores)->toBe(1);
});

it('marks a datastore it could not read as offline rather than empty', function (): void {
    // An unmounted NFS export still appears in the listing, reporting zeroes.
    // "0% used" is a comfortable lie; the row has to say it is unreadable.
    Http::fake(['*/api2/json/cluster/resources' => Http::response(['data' => pollStatusPayload(
        nodes: [nodeResourceRow($this->node->name)],
        storages: [storageRow('nfs-dead', $this->node->name, status: 'unknown')],
    )], 200)]);

    $this->service->handle($this->node);

    $datastores = app(NodeResourceSnapshotCache::class)->for($this->node)->datastores;

    expect($datastores)->toHaveCount(1)
        ->and($datastores[0]->online)->toBeFalse()
        ->and($datastores[0]->usage->percent)->toBe(0.0);
});

it('leaves the last resource snapshot alone when a poll fails', function (): void {
    $reachable = true;
    Http::fake(['*/api2/json/cluster/resources' => function () use (&$reachable) {
        if (! $reachable) {
            throw new ConnectionException('Connection refused');
        }

        return Http::response(['data' => pollStatusPayload(
            nodes: [nodeResourceRow($this->node->name)],
        )], 200);
    }]);

    $this->service->handle($this->node);
    $observedAt = app(NodeResourceSnapshotCache::class)->for($this->node)->observedAt;

    $reachable = false;
    $this->service->handle($this->node->refresh());

    expect(app(NodeResourceSnapshotCache::class)->for($this->node)->observedAt)
        ->toEqual($observedAt);
});

it('ignores guests belonging to another node in the cluster', function (): void {
    // /cluster/resources answers for every member. vmids are unique per cluster,
    // not per node, so an unfiltered map silently attributes a neighbor's guest
    // to this node -- and the number looks perfectly plausible.
    Http::fake(['*/api2/json/cluster/resources' => Http::response(['data' => pollStatusPayload([
        guestRow(100, 'running', $this->node->name),
        guestRow(200, 'running', 'some-other-node'),
    ])], 200)]);

    $this->service->handle($this->node);

    expect(app(GuestStateCache::class)->for($this->node))->toBe([100 => 'running']);
});

it('leaves the last known guest states alone when a poll fails', function (): void {
    $reachable = true;
    Http::fake(['*/api2/json/cluster/resources' => function () use (&$reachable) {
        if (! $reachable) {
            throw new ConnectionException('Connection refused');
        }

        return Http::response(['data' => pollStatusPayload([
            guestRow(100, 'running', $this->node->name),
        ])], 200);
    }]);

    $this->service->handle($this->node);

    $reachable = false;
    $this->service->handle($this->node->refresh());

    // One failed poll is not evidence a guest changed state. The map stands
    // until it expires on its own.
    expect(app(GuestStateCache::class)->for($this->node))->toBe([100 => 'running']);
});

it('says unknown rather than stopped for a guest it cannot vouch for', function (): void {
    $server = Server::factory()->for($this->node)->create(['vmid' => 100]);
    $cache = app(GuestStateCache::class);

    // Never polled.
    expect($cache->stateFor($server))->toBeNull();

    // Polled, but PVE did not mention this guest -- usually removed outside
    // Convoy. Answering `stopped` would invite someone to press Start on it.
    $cache->put($this->node, [999 => 'running']);
    expect($cache->stateFor($server))->toBeNull();

    $cache->put($this->node, [100 => 'running']);
    expect($cache->stateFor($server))->toBe(PowerState::RUNNING);
});

it('expires the guest map with the node status it was observed alongside', function (): void {
    // Asserted on the expiry handed to the cache rather than by traveling past
    // it: `ArrayStore` (the test driver) expires entries against `microtime()`,
    // so `$this->travel()` -- which only moves Carbon's clock -- never ages a
    // cache entry out. The node-status assertions above work because those read
    // `status_checked_at` through Carbon.
    //
    // Time is frozen so the expiry the service computes and the one asserted
    // here are the same instant rather than microseconds apart.
    $this->freezeTime();
    Cache::spy();

    Http::fake(['*/api2/json/cluster/resources' => Http::response(['data' => pollStatusPayload([
        guestRow(100, 'running', $this->node->name),
    ])], 200)]);

    $this->service->handle($this->node);

    // Both facts come from one response, so neither may outlive the other: a
    // node reading `online` beside guests reading `unknown` is unreadable.
    Cache::shouldHaveReceived('put')->once()->withArgs(
        fn (string $key, array $value, $expiry) => $key === "node:{$this->node->id}:vm-states"
            && $value['states'] === [100 => 'running']
            && $value['observed_at'] === now()->subSeconds(20)->getTimestampMs()
            && $expiry->equalTo(now()->addMinutes(Node::STATUS_TTL_MINUTES))
    );
});

it('records what Proxmox says about a registered storage', function (): void {
    $storage = Storage::factory()->create(['name' => 'local-lvm']);
    $this->node->storages()->attach($storage);

    Http::fake(['*/api2/json/cluster/resources' => Http::response(['data' => pollStatusPayload(
        nodes: [nodeResourceRow($this->node->name)],
        storages: [storageRow(
            'local-lvm',
            $this->node->name,
            used: 900,
            total: 1000,
            shared: false,
            pluginType: 'lvmthin',
            content: 'images,rootdir',
        )],
    )], 200)]);

    $this->service->handle($this->node);

    // What the storage *is* lands on the definition; how full it is lands on
    // this node's link, because capacity is observed per mount.
    expect($storage->refresh())
        ->pve_type->toBe('lvmthin')
        ->is_pve_shared->toBeFalse()
        ->pve_content->toBe('images,rootdir');

    $link = linkFor($this->node, $storage);
    expect($link->discovered_total)->toBe(1000)
        ->and($link->discovered_used)->toBe(900)
        ->and($link->discovered_at)->not->toBeNull();
});

it('adopts the content types Proxmox reports, correcting a stale answer', function (): void {
    // The flags used to be tick boxes on the edit form, so a storage could carry
    // an answer PVE disagreed with -- here, one that has since stopped accepting
    // backups and started accepting containers. The poll settles it.
    $storage = Storage::factory()->create([
        'name' => 'local-lvm',
        'pve_content' => 'images,backup',
    ]);
    $this->node->storages()->attach($storage);

    Http::fake(['*/api2/json/cluster/resources' => Http::response(['data' => pollStatusPayload(
        nodes: [nodeResourceRow($this->node->name)],
        storages: [storageRow(
            'local-lvm',
            $this->node->name,
            used: 900,
            total: 1000,
            shared: false,
            pluginType: 'lvmthin',
            content: 'images,rootdir',
        )],
    )], 200)]);

    $this->service->handle($this->node);

    expect($storage->refresh())
        ->stores_kvm->toBeTrue()
        ->stores_lxc->toBeTrue()
        ->stores_backups->toBeFalse()
        ->stores_lxc_templates->toBeFalse()
        ->stores_iso->toBeFalse()
        ->stores_snippets->toBeFalse();
});

it('leaves the content flags alone when the row carried no content list', function (): void {
    // No list is a report that did not say, not a storage that holds nothing.
    // Deriving from it would strip every flag and quietly take the storage out
    // of every allocation the panel offers.
    $storage = Storage::factory()->create([
        'name' => 'quiet-pool',
        'pve_content' => 'images,backup',
    ]);
    $this->node->storages()->attach($storage);

    Http::fake(['*/api2/json/cluster/resources' => Http::response(['data' => pollStatusPayload(
        nodes: [nodeResourceRow($this->node->name)],
        storages: [storageRow(
            'quiet-pool',
            $this->node->name,
            used: 10,
            total: 100,
            shared: false,
            pluginType: 'dir',
            content: null,
        )],
    )], 200)]);

    $this->service->handle($this->node);

    expect($storage->refresh())
        ->stores_kvm->toBeTrue()
        ->stores_backups->toBeTrue();
});

it('identifies a Proxmox Backup Server datastore by its type alone', function (): void {
    // PBS needs no model of its own: it arrives as an ordinary storage row whose
    // plugintype says `pbs`, marked shared by PVE, carrying backups only.
    $storage = Storage::factory()->create(['name' => 'pbs-main']);
    $this->node->storages()->attach($storage);

    Http::fake(['*/api2/json/cluster/resources' => Http::response(['data' => pollStatusPayload(
        nodes: [nodeResourceRow($this->node->name)],
        storages: [storageRow(
            'pbs-main',
            $this->node->name,
            used: 4_000,
            total: 20_000,
            shared: true,
            pluginType: 'pbs',
            content: 'backup',
        )],
    )], 200)]);

    $this->service->handle($this->node);

    expect($storage->refresh())
        ->pve_type->toBe('pbs')
        ->is_pve_shared->toBeTrue()
        ->pve_content->toBe('backup');
});

it('keeps the last known capacity when a storage stops reporting', function (): void {
    $storage = Storage::factory()->create(['name' => 'nfs-flaky']);
    $this->node->storages()->attach($storage);

    $reporting = true;
    Http::fake(['*/api2/json/cluster/resources' => function () use (&$reporting) {
        return Http::response(['data' => pollStatusPayload(
            nodes: [nodeResourceRow($this->node->name)],
            storages: [storageRow(
                'nfs-flaky',
                $this->node->name,
                used: 500,
                total: 1000,
                status: $reporting ? 'available' : 'unknown',
            )],
        )], 200);
    }]);

    $this->service->handle($this->node);
    expect(linkFor($this->node, $storage)->discovered_used)->toBe(500);

    // PVE could not read it this time round. Blanking the figures would turn a
    // brief outage into "capacity unknown" everywhere it is shown.
    $reporting = false;
    $this->service->handle($this->node->refresh());

    $link = linkFor($this->node, $storage);
    expect($link->discovered_used)->toBe(500)
        ->and($link->discovered_total)->toBe(1000);
});

it('leaves storages registered on another node alone', function (): void {
    $mine = Storage::factory()->create(['name' => 'shared-name']);
    $theirs = Storage::factory()->create(['name' => 'shared-name']);
    $otherNode = Node::factory()->create();
    $this->node->storages()->attach($mine);
    $otherNode->storages()->attach($theirs);

    Http::fake(['*/api2/json/cluster/resources' => Http::response(['data' => pollStatusPayload(
        nodes: [nodeResourceRow($this->node->name)],
        storages: [storageRow('shared-name', $this->node->name, used: 10, total: 100)],
    )], 200)]);

    $this->service->handle($this->node);

    // Same PVE name on two standalone hosts is two definitions, and a poll of
    // one host may only ever write its own figures.
    expect(linkFor($this->node, $mine)->discovered_used)->toBe(10)
        ->and(linkFor($otherNode, $theirs)->discovered_used)->toBeNull();
});

it('records the PVE cluster a node belongs to, identified by its CA', function (): void {
    $this->clusterStatus = clusteredStatus('prod-cluster', [$this->node->name]);
    $this->caFingerprint = 'AA:BB:CC';
    Http::fake(['*/api2/json/cluster/resources' => Http::response(['data' => pollStatusPayload()], 200)]);

    $this->service->handle($this->node);

    $cluster = $this->node->refresh()->cluster;
    expect($cluster)->not->toBeNull()
        ->and($cluster->fingerprint)->toBe('AA:BB:CC')
        ->and($cluster->name)->toBe('prod-cluster')
        ->and($cluster->member_names)->toBe([$this->node->name]);
});

it('never confuses two clusters that share a name', function (): void {
    // Somebody else's cluster, also called `proxmox`. The name used to be the
    // identity, which glued these together and offered pools across them.
    $other = Cluster::factory()->create([
        'name' => 'proxmox',
        'fingerprint' => '11:11',
        'member_names' => ['their-pve'],
    ]);

    $this->clusterStatus = clusteredStatus('proxmox', [$this->node->name]);
    $this->caFingerprint = '22:22';
    Http::fake(['*/api2/json/cluster/resources' => Http::response(['data' => pollStatusPayload()], 200)]);

    $this->service->handle($this->node);

    $cluster = $this->node->refresh()->cluster;
    expect($cluster->id)->not->toBe($other->id)
        ->and($cluster->fingerprint)->toBe('22:22')
        ->and($other->refresh()->member_names)->toBe(['their-pve']);
});

it('gives a standalone host its own scope without asking for a certificate', function (): void {
    // No `type=cluster` row is how PVE says "not clustered" -- not an error.
    // Standalone scopes are keyed to the node, never to its CA: a node
    // separated from a cluster without a reinstall still carries the old
    // cluster's certificate, and keying by it would glue it back on.
    Http::fake(['*/api2/json/cluster/resources' => Http::response(['data' => pollStatusPayload()], 200)]);

    $this->service->handle($this->node);

    $cluster = $this->node->refresh()->cluster;
    expect($cluster)->not->toBeNull()
        ->and($cluster->fingerprint)->toBeNull()
        ->and($cluster->name)->toBeNull()
        ->and($cluster->member_names)->toBe([$this->node->name]);

    Http::assertNotSent(fn ($request) => str_contains($request->url(), '/certificates/info'));
});

it('keeps the known cluster when only the cluster lookup fails', function (): void {
    $this->clusterStatus = clusteredStatus('prod-cluster', [$this->node->name]);
    Http::fake(['*/api2/json/cluster/resources' => Http::response(['data' => pollStatusPayload()], 200)]);
    $this->service->handle($this->node);

    $clusterId = $this->node->refresh()->cluster_id;

    // pveproxy answered /cluster/resources by itself, and pvedaemon, which every
    // call that changes a server goes through, didn't answer this one.
    $this->clusterStatus = false;
    $this->service->handle($this->node->refresh());

    expect($this->node->refresh()->cluster_id)->toBe($clusterId)
        ->and($this->node->cluster->name)->toBe('prod-cluster')
        ->and($this->node->status)->toBe(NodeStatus::UNREACHABLE)
        ->and($this->node->status_code)->toBe(ConnectionErrorCode::PROXMOX_UNREACHABLE);
});

it('leaves a node unresolved when the certificate lookup fails', function (): void {
    $this->clusterStatus = clusteredStatus('prod-cluster', [$this->node->name]);
    $this->caFingerprint = false;
    Http::fake(['*/api2/json/cluster/resources' => Http::response(['data' => pollStatusPayload()], 200)]);

    $this->service->handle($this->node);

    // Unidentified is a safe state -- nothing links, nothing merges -- and the
    // node is still demonstrably up.
    expect($this->node->refresh()->cluster_id)->toBeNull()
        ->and($this->node->status)->toBe(NodeStatus::ONLINE);
});

it('does not refetch the certificate once the cluster is known', function (): void {
    $this->clusterStatus = clusteredStatus('prod-cluster', [$this->node->name]);
    Http::fake(['*/api2/json/cluster/resources' => Http::response(['data' => pollStatusPayload()], 200)]);

    $this->service->handle($this->node);
    $this->service->handle($this->node->refresh());

    // Identity questions are only asked when something suggests the answer
    // moved; the steady-state poll stays at its usual request count.
    Http::assertSentCount(5); // 2 x (resources + status) + 1 x certificates
});

it('does not ask for the cluster when the node is unreachable', function (): void {
    Http::fake(['*/api2/json/cluster/resources' => fn () => throw new ConnectionException('refused')]);

    $this->service->handle($this->node);

    // The whole point of ordering it second: a down node must not cost two timeouts.
    Http::assertNotSent(fn ($request) => str_contains($request->url(), '/cluster/status'));
});

it('attaches a shared pool to every clustered node Proxmox reports it on', function (): void {
    $cluster = Cluster::factory()->create([
        'name' => 'prod',
        'fingerprint' => 'FF:00',
        'member_names' => [$this->node->name, 'pve-2'],
    ]);
    $peer = Node::factory()->create([
        'name' => 'pve-2',
        'cluster_id' => $cluster->id,
    ]);
    $storage = Storage::factory()->create(['name' => 'ceph-vm', 'cluster_id' => $cluster->id]);
    $this->node->storages()->attach($storage);

    $this->clusterStatus = clusteredStatus('prod', [$this->node->name, 'pve-2']);
    $this->caFingerprint = 'FF:00';
    Http::fake(['*/api2/json/cluster/resources' => Http::response(['data' => pollStatusPayload(
        nodes: [nodeResourceRow($this->node->name)],
        storages: [
            storageRow('ceph-vm', $this->node->name, used: 1, total: 10, shared: true, pluginType: 'rbd'),
            storageRow('ceph-vm', 'pve-2', used: 1, total: 10, shared: true, pluginType: 'rbd'),
        ],
    )], 200)]);

    $this->service->handle($this->node);

    // Which nodes reach a pool is Proxmox's answer, not something to ask for.
    // Both sides are sorted: the polled node's name comes from a factory, so it
    // collates either side of 'pve-2' depending on the run.
    expect($storage->refresh()->nodes()->pluck('name')->sort()->values()->all())
        ->toBe(collect([$this->node->name, 'pve-2'])->sort()->values()->all());
});

it('never links a local storage that merely shares a name', function (): void {
    $cluster = Cluster::factory()->create([
        'name' => 'prod',
        'fingerprint' => 'FF:00',
        'member_names' => [$this->node->name, 'pve-2'],
    ]);
    $peer = Node::factory()->create([
        'name' => 'pve-2',
        'cluster_id' => $cluster->id,
    ]);
    $storage = Storage::factory()->create(['name' => 'local-lvm', 'cluster_id' => $cluster->id]);
    $this->node->storages()->attach($storage);

    $this->clusterStatus = clusteredStatus('prod', [$this->node->name, 'pve-2']);
    $this->caFingerprint = 'FF:00';
    Http::fake(['*/api2/json/cluster/resources' => Http::response(['data' => pollStatusPayload(
        nodes: [nodeResourceRow($this->node->name)],
        storages: [
            storageRow('local-lvm', $this->node->name, used: 1, total: 10, shared: false, pluginType: 'lvmthin'),
            storageRow('local-lvm', 'pve-2', used: 5, total: 10, shared: false, pluginType: 'lvmthin'),
        ],
    )], 200)]);

    $this->service->handle($this->node);

    // One cluster-wide definition, but each node's `local-lvm` is a physically
    // different disk. A link is a statement about reachability, so a local
    // definition gains one only when an operator registers it on that node.
    expect($storage->refresh()->nodes()->count())->toBe(1)
        ->and($peer->storages()->count())->toBe(0);
});

it('does not link a shared pool onto a node in another cluster', function (): void {
    // A stranger whose node name collides with a member of this cluster --
    // the strongest version of the trap, and why peers are resolved through
    // the scope rather than by name alone.
    $stranger = Node::factory()->create([
        'name' => 'pve-2',
        'cluster_id' => Cluster::factory()->create([
            'name' => 'somewhere-else',
            'fingerprint' => '99:99',
        ])->id,
    ]);

    $cluster = Cluster::factory()->create([
        'name' => 'prod',
        'fingerprint' => 'FF:00',
        'member_names' => [$this->node->name, 'pve-2'],
    ]);
    $this->node->forceFill(['cluster_id' => $cluster->id])->save();
    $storage = Storage::factory()->create(['name' => 'ceph-vm', 'cluster_id' => $cluster->id]);
    $this->node->storages()->attach($storage);

    $this->clusterStatus = clusteredStatus('prod', [$this->node->name, 'pve-2']);
    $this->caFingerprint = 'FF:00';
    Http::fake(['*/api2/json/cluster/resources' => Http::response(['data' => pollStatusPayload(
        nodes: [nodeResourceRow($this->node->name)],
        storages: [
            storageRow('ceph-vm', 'pve-2', used: 1, total: 10, shared: true, pluginType: 'rbd'),
        ],
    )], 200)]);

    $this->service->handle($this->node);

    expect($stranger->storages()->count())->toBe(0);
});

it('links nothing beyond itself for a standalone host', function (): void {
    $storage = Storage::factory()->create(['name' => 'ceph-vm']);
    $this->node->storages()->attach($storage);

    Http::fake(['*/api2/json/cluster/resources' => Http::response(['data' => pollStatusPayload(
        nodes: [nodeResourceRow($this->node->name)],
        storages: [storageRow('ceph-vm', $this->node->name, used: 1, total: 10, shared: true)],
    )], 200)]);

    $this->service->handle($this->node);

    expect($storage->refresh()->nodes()->count())->toBe(1);
});

it('folds per-node rows into one definition when the cluster is discovered', function (): void {
    // The shape the v4 upgrade migration leaves behind: every node in its own
    // singleton scope, each with its own `ceph-vm` row linked to itself --
    // which was also v4's answer to registering one pool through three nodes.
    $myScope = Cluster::factory()->standalone()->create();
    $peerScope = Cluster::factory()->standalone()->create();
    $this->node->forceFill(['cluster_id' => $myScope->id])->save();
    $peer = Node::factory()->create([
        'name' => 'pve-2',
        'cluster_id' => $peerScope->id,
    ]);

    $mine = Storage::factory()->create(['name' => 'ceph-vm', 'cluster_id' => $myScope->id]);
    $theirs = Storage::factory()->create(['name' => 'ceph-vm', 'cluster_id' => $peerScope->id]);
    $this->node->storages()->attach($mine);
    $peer->storages()->attach($theirs);

    $this->clusterStatus = clusteredStatus('prod', [$this->node->name, 'pve-2']);
    $this->caFingerprint = 'AB:12';
    Http::fake(['*/api2/json/cluster/resources' => Http::response(['data' => pollStatusPayload()], 200)]);

    $this->service->handle($this->node);
    $this->service->handle($peer);

    // One definition, both links, and the emptied singletons are gone.
    expect(Storage::query()->where('name', 'ceph-vm')->count())->toBe(1);

    $survivor = Storage::query()->where('name', 'ceph-vm')->first();
    expect($survivor->cluster_id)->toBe($this->node->refresh()->cluster_id)
        ->and($peer->refresh()->cluster_id)->toBe($this->node->cluster_id)
        ->and($survivor->nodes()->pluck('name')->sort()->values()->all())
        ->toBe(collect([$this->node->name, 'pve-2'])->sort()->values()->all())
        ->and(Cluster::query()->whereNull('fingerprint')->count())->toBe(0);
});

it('moves a node that left its cluster into a fresh scope and severs its links', function (): void {
    // `pvecm delnode` -- or the discouraged separate-without-reinstall, whose
    // stale certificate is exactly why standalone scopes are never keyed by CA.
    $cluster = Cluster::factory()->create([
        'name' => 'prod',
        'fingerprint' => 'FF:AA',
        'member_names' => [$this->node->name, 'pve-2'],
    ]);
    $this->node->forceFill(['cluster_id' => $cluster->id])->save();
    $shared = Storage::factory()->create(['name' => 'ceph-vm', 'cluster_id' => $cluster->id]);
    $this->node->storages()->attach($shared);

    // Default $this->clusterStatus: no cluster row any more.
    Http::fake(['*/api2/json/cluster/resources' => Http::response(['data' => pollStatusPayload()], 200)]);

    $this->service->handle($this->node);

    $this->node->refresh();
    // The pool belongs to the cluster it left; a node that cannot prove it
    // reaches it must not be offered it.
    expect($this->node->cluster->fingerprint)->toBeNull()
        ->and($this->node->storages()->count())->toBe(0)
        ->and($shared->refresh()->cluster_id)->toBe($cluster->id);
});

it('flags a cluster whose reported members share nothing with the record', function (): void {
    // Same CA, wholly different members: either every node was renamed at
    // once, or a dirty-separated node re-clustered on the old certificate.
    // Both deserve a human; neither should silently rewrite the record.
    $cluster = Cluster::factory()->create([
        'name' => 'prod',
        'fingerprint' => 'FF:AA',
        'member_names' => ['old-1', 'old-2'],
    ]);
    $this->node->forceFill(['cluster_id' => $cluster->id])->save();

    $this->clusterStatus = clusteredStatus('prod', [$this->node->name, 'new-2']);
    $this->caFingerprint = 'FF:AA';
    Http::fake(['*/api2/json/cluster/resources' => Http::response(['data' => pollStatusPayload()], 200)]);

    $this->service->handle($this->node);

    $cluster->refresh();
    expect($cluster->flagged_at)->not->toBeNull()
        ->and($cluster->flag_reason)->toBe(ClusterFlagReason::DISJOINT_MEMBERS)
        ->and($cluster->flag_properties)->toBe([
            'reported' => [$this->node->name, 'new-2'],
            'reported_name' => 'prod',
            'recorded' => ['old-1', 'old-2'],
        ])
        ->and($cluster->member_names)->toBe(['old-1', 'old-2']);
});

it('clears the cluster flag once the reported members overlap the record again', function (): void {
    $cluster = Cluster::factory()->create([
        'name' => 'prod',
        'fingerprint' => 'FF:AA',
        'member_names' => [$this->node->name, 'old-2'],
        'flagged_at' => now(),
        'flag_reason' => ClusterFlagReason::DISJOINT_MEMBERS,
        'flag_properties' => ['reported' => ['new-1', 'new-2'], 'recorded' => [$this->node->name, 'old-2']],
    ]);
    $this->node->forceFill(['cluster_id' => $cluster->id])->save();

    $this->clusterStatus = clusteredStatus('prod', [$this->node->name, 'new-2']);
    $this->caFingerprint = 'FF:AA';
    Http::fake(['*/api2/json/cluster/resources' => Http::response(['data' => pollStatusPayload()], 200)]);

    $this->service->handle($this->node);

    expect($cluster->refresh())
        ->flagged_at->toBeNull()
        ->flag_reason->toBeNull()
        ->member_names->toBe([$this->node->name, 'new-2']);
});

it('severs a confirmed link the cluster no longer reports', function (): void {
    $cluster = Cluster::factory()->create([
        'name' => 'prod',
        'fingerprint' => 'FF:00',
        'member_names' => [$this->node->name, 'pve-2'],
    ]);
    $this->node->forceFill(['cluster_id' => $cluster->id])->save();
    $peer = Node::factory()->create([
        'name' => 'pve-2',
        'cluster_id' => $cluster->id,
    ]);
    $storage = Storage::factory()->create(['name' => 'nfs-old', 'cluster_id' => $cluster->id]);
    $this->node->storages()->attach($storage, ['discovered_total' => 10, 'discovered_used' => 1, 'discovered_at' => now()->subMinute()]);
    $peer->storages()->attach($storage, ['discovered_total' => 10, 'discovered_used' => 1, 'discovered_at' => now()->subMinute()]);

    $this->clusterStatus = clusteredStatus('prod', [$this->node->name, 'pve-2']);
    $this->caFingerprint = 'FF:00';
    // The response vouches for both members as online, and reports the pool on
    // the polled node only: pve-2 was removed from the storage's node list.
    Http::fake(['*/api2/json/cluster/resources' => Http::response(['data' => pollStatusPayload(
        nodes: [nodeResourceRow($this->node->name), nodeResourceRow('pve-2')],
        storages: [storageRow('nfs-old', $this->node->name, used: 1, total: 10, shared: true)],
    )], 200)]);

    $this->service->handle($this->node);

    expect($storage->refresh()->nodes()->pluck('name')->all())->toBe([$this->node->name]);
});

it('leaves links alone when unconfirmed or when the member is not vouched for', function (): void {
    $cluster = Cluster::factory()->create([
        'name' => 'prod',
        'fingerprint' => 'FF:00',
        'member_names' => [$this->node->name, 'pve-2', 'pve-3'],
    ]);
    $this->node->forceFill(['cluster_id' => $cluster->id])->save();
    $fresh = Node::factory()->create(['name' => 'pve-2', 'cluster_id' => $cluster->id]);
    $down = Node::factory()->create(['name' => 'pve-3', 'cluster_id' => $cluster->id]);

    $storage = Storage::factory()->create(['name' => 'nfs-a', 'cluster_id' => $cluster->id]);
    // An operator's fresh registration PVE has not acknowledged yet: their
    // claim to make, so it stays visible for them to see and fix.
    $fresh->storages()->attach($storage);
    // Confirmed once, but its node is offline in this response: absent is not
    // detached, and severing would turn an outage into a config change.
    $down->storages()->attach($storage, ['discovered_total' => 10, 'discovered_used' => 1, 'discovered_at' => now()->subMinute()]);

    $this->clusterStatus = clusteredStatus('prod', [$this->node->name, 'pve-2', 'pve-3']);
    $this->caFingerprint = 'FF:00';
    Http::fake(['*/api2/json/cluster/resources' => Http::response(['data' => pollStatusPayload(
        nodes: [
            nodeResourceRow($this->node->name),
            nodeResourceRow('pve-2'),
            nodeResourceRow('pve-3', ['status' => 'offline']),
        ],
        storages: [],
    )], 200)]);

    $this->service->handle($this->node);

    expect($storage->refresh()->nodes()->pluck('name')->sort()->values()->all())
        ->toBe(['pve-2', 'pve-3']);
});

/** A server a migration moved away from `$source` without seeing VMID 107 go. */
function serverWithUnconfirmedSource(Node $source): Server
{
    $server = Server::factory()->create(['node_id' => Node::factory()->create()->id, 'vmid' => 900]);
    $server->raiseFlag(ServerFlagReason::MIGRATION_SOURCE_UNCONFIRMED, [
        'node' => $source->name,
        'node_id' => $source->id,
        'vmid' => 107,
    ]);

    return $server;
}

it('clears the flag once the node a migration left answers without the old VMID', function (): void {
    $server = serverWithUnconfirmedSource($this->node);
    Http::fake(['*/api2/json/cluster/resources' => Http::response(['data' => pollStatusPayload(
        guests: [guestRow(108, 'running', 'pve')],
    )], 200)]);

    $this->service->handle($this->node);

    expect($server->fresh())->flagged_at->toBeNull()->flag_reason->toBeNull();
});

it('keeps the flag while the node still has the old VMID', function (): void {
    $server = serverWithUnconfirmedSource($this->node);
    Http::fake(['*/api2/json/cluster/resources' => Http::response(['data' => pollStatusPayload(
        guests: [guestRow(107, 'stopped', 'pve')],
    )], 200)]);

    $this->service->handle($this->node);

    expect($server->fresh())
        ->flag_reason->toBe(ServerFlagReason::MIGRATION_SOURCE_UNCONFIRMED)
        ->flag_properties->toBe(['node' => $this->node->name, 'node_id' => $this->node->id, 'vmid' => 107]);
});

it('says when the old VMID is running beside the server that replaced it', function (): void {
    $server = serverWithUnconfirmedSource($this->node);
    $flag = ['node' => $this->node->name, 'node_id' => $this->node->id, 'vmid' => 107];
    $status = 'running';
    Http::fake(['*/api2/json/cluster/resources' => function () use (&$status) {
        return Http::response(['data' => pollStatusPayload(guests: [guestRow(107, $status, 'pve')])], 200);
    }]);

    $this->service->handle($this->node);
    expect($server->fresh()->flag_properties)->toBe([...$flag, 'is_running' => true]);

    $status = 'stopped';
    $this->service->handle($this->node);
    expect($server->fresh()->flag_properties)->toBe($flag);
});

it('leaves the flag to the poll of the node the copy was left on', function (): void {
    $server = serverWithUnconfirmedSource(Node::factory()->create(['name' => 'elsewhere']));
    Http::fake(['*/api2/json/cluster/resources' => Http::response(['data' => pollStatusPayload()], 200)]);

    $this->service->handle($this->node);

    // A node that is still out of reach isn't polled at all, so nothing here
    // may clear the flag for it.
    expect($server->fresh()->flag_reason)->toBe(ServerFlagReason::MIGRATION_SOURCE_UNCONFIRMED);
});

it('files a cluster founded by a separated node apart from the one it left, on the same CA', function (bool $isPolledInBetween): void {
    // `pvecm delnode` without a reinstall, then `pvecm create`: the node keeps
    // the old cluster's CA.
    $old = Cluster::factory()->create(['name' => 'prod', 'fingerprint' => 'FF:AA', 'member_names' => [$this->node->name, 'pve-2']]);
    $peer = Node::factory()->create(['name' => 'pve-2', 'cluster_id' => $old->id]);
    $this->node->forceFill(['cluster_id' => $old->id])->save();
    $this->caFingerprint = 'FF:AA';
    Http::fake(['*/api2/json/cluster/resources' => Http::response(['data' => pollStatusPayload()], 200)]);

    if ($isPolledInBetween) {
        $this->service->handle($this->node);
        $this->clusterStatus = clusteredStatus('prod', ['pve-2']);
        $this->service->handle($peer);
    }

    $this->clusterStatus = clusteredStatus('second', [$this->node->name]);
    $this->service->handle($this->node->refresh());
    $this->clusterStatus = clusteredStatus('prod', ['pve-2']);
    $this->service->handle($peer->refresh());

    expect($old->refresh())
        ->name->toBe('prod')
        ->member_names->toBe(['pve-2'])
        ->flagged_at->toBeNull()
        ->and($peer->refresh()->cluster_id)->toBe($old->id)
        ->and($this->node->refresh()->cluster)
        ->id->not->toBe($old->id)
        ->name->toBe('second')
        ->fingerprint->toBe('FF:AA');
})->with(['seen on its own first' => true, 'never seen on its own' => false]);

it('keeps the local storages of a node that leaves its cluster', function (): void {
    $cluster = Cluster::factory()->create(['name' => 'prod', 'fingerprint' => 'FF:AA', 'member_names' => [$this->node->name, 'pve-2']]);
    $peer = Node::factory()->create(['name' => 'pve-2', 'cluster_id' => $cluster->id]);
    $this->node->forceFill(['cluster_id' => $cluster->id])->save();

    $local = Storage::factory()->create(['name' => 'local-lvm', 'cluster_id' => $cluster->id, 'is_pve_shared' => false, 'reserved_bytes' => 1]);
    $ceph = Storage::factory()->create(['name' => 'ceph-vm', 'cluster_id' => $cluster->id, 'is_pve_shared' => true]);

    foreach ([$this->node, $peer] as $node) {
        $node->storages()->attach($local, ['discovered_total' => 10, 'discovered_used' => 1, 'discovered_at' => now()]);
        $node->storages()->attach($ceph);
    }

    $local->setSettingsOn($this->node, ['reserved_bytes' => 5]);
    $mine = Server::factory()->create(['node_id' => $this->node->id, 'storage_id' => $local->id]);
    $theirs = Server::factory()->create(['node_id' => $peer->id, 'storage_id' => $local->id]);
    $disk = ServerDisk::factory()->create(['server_id' => $mine->id, 'storage_id' => $local->id]);

    // No cluster row any more.
    Http::fake([
        '*/api2/json/cluster/resources' => Http::response(['data' => pollStatusPayload()], 200),
        "*/qemu/{$mine->vmid}/config" => Http::response(['data' => ['name' => $mine->name]]),
    ]);
    $this->service->handle($this->node);

    $own = $this->node->refresh()->storages()->sole();

    expect($own)
        ->id->not->toBe($local->id)
        ->name->toBe('local-lvm')
        ->cluster_id->toBe($this->node->cluster_id)
        ->reserved_bytes->toBe(5)
        ->and($mine->refresh()->storage_id)->toBe($own->id)
        ->and($disk->refresh()->storage_id)->toBe($own->id)
        ->and($theirs->refresh()->storage_id)->toBe($local->id)
        ->and($peer->storages()->count())->toBe(2);
});

it('keeps a shared storage a node still reaches after it leaves its cluster, with its backups', function (): void {
    $cluster = Cluster::factory()->create(['name' => 'prod', 'fingerprint' => 'FF:AA', 'member_names' => [$this->node->name, 'pve-2']]);
    $peer = Node::factory()->create(['name' => 'pve-2', 'cluster_id' => $cluster->id]);
    $this->node->forceFill(['cluster_id' => $cluster->id])->save();

    $make = fn (string $name) => Storage::factory()->create(['name' => $name, 'cluster_id' => $cluster->id, 'is_pve_shared' => true]);
    [$nas, $pbs, $ceph] = [$make('nas'), $make('pbs'), $make('ceph-vm')];

    foreach ([$this->node, $peer] as $node) {
        $node->storages()->attach([$nas->id, $pbs->id, $ceph->id]);
    }

    $mine = Server::factory()->create(['node_id' => $this->node->id]);
    $theirs = Server::factory()->create(['node_id' => $peer->id]);
    $myBackup = Backup::factory()->for($mine)->create(['storage_id' => $nas->id]);
    $theirBackup = Backup::factory()->for($theirs)->create(['storage_id' => $nas->id]);

    // No cluster row any more. The share is mounted, the backup server doesn't answer, and the
    // pool isn't in the node's config.
    Http::fake(['*/api2/json/cluster/resources' => Http::response(['data' => pollStatusPayload(
        nodes: [nodeResourceRow($this->node->name)],
        storages: [
            storageRow('nas', $this->node->name, shared: true, pluginType: 'nfs', content: 'backup'),
            storageRow('pbs', $this->node->name, status: 'unknown', shared: true, pluginType: 'pbs', content: 'backup'),
        ],
    )], 200), "*/qemu/{$mine->vmid}/config" => Http::response(['data' => ['name' => $mine->hostname]])]);
    $this->service->handle($this->node);

    $own = $this->node->refresh()->storages()->sole();

    expect($own)->id->not->toBe($nas->id)->name->toBe('nas')->cluster_id->toBe($this->node->cluster_id)
        ->and($myBackup->refresh()->storage_id)->toBe($own->id)
        ->and($theirBackup->refresh()->storage_id)->toBe($nas->id)
        ->and($peer->storages()->count())->toBe(3);
});

it('keeps a joining node its own limits for a local storage, and counts only its own servers against them', function (): void {
    $cluster = Cluster::factory()->create(['name' => 'prod', 'fingerprint' => 'FF:AA', 'member_names' => ['pve-2']]);
    $peer = Node::factory()->create(['name' => 'pve-2', 'cluster_id' => $cluster->id]);
    $theirs = Storage::factory()->create([
        'name' => 'local-lvm', 'cluster_id' => $cluster->id, 'is_pve_shared' => false,
        'size' => 100 * 1024 ** 3, 'overallocate' => 0,
    ]);
    $peer->storages()->attach($theirs);
    ServerDisk::factory()->create([
        'server_id' => Server::factory()->create(['node_id' => $peer->id])->id,
        'storage_id' => $theirs->id,
        'size' => 90 * 1024 ** 3,
    ]);

    $scope = Cluster::factory()->standalone()->create();
    $this->node->forceFill(['cluster_id' => $scope->id])->save();
    $mine = Storage::factory()->create([
        'name' => 'local-lvm', 'cluster_id' => $scope->id, 'is_pve_shared' => false,
        'overallocate' => 50, 'is_placement_target' => false,
    ]);
    $this->node->storages()->attach($mine);

    $this->clusterStatus = clusteredStatus('prod', [$this->node->name, 'pve-2']);
    $this->caFingerprint = 'FF:AA';
    Http::fake([
        '*/api2/json/cluster/resources' => Http::response(['data' => pollStatusPayload()], 200),
        '*/storage' => Http::response(['data' => []], 200),
    ]);
    $this->service->handle($this->node);

    $storage = $this->node->refresh()->storages()->withUsageSums($this->node)->sole();
    $capacity = app(StorageCapacityService::class);

    expect($storage->id)->toBe($theirs->id)
        ->and($storage->settingsOn($this->node))->toBe(['reserved_bytes' => null, 'overallocate' => 50, 'is_placement_target' => false])
        ->and($storage->settingsOn($peer))->toBe(['reserved_bytes' => null, 'overallocate' => 0, 'is_placement_target' => true])
        ->and($storage->server_usage)->toBe(0)
        ->and($capacity->rejects($this->node, $storage, 20 * 1024 ** 3))->toBeNull()
        ->and($capacity->rejects($peer, $storage, 20 * 1024 ** 3))->toContain('overallocation');
});

it('stops offering a NAT network that Proxmox no longer has', function (): void {
    $nat = NetworkInterface::create(['node_id' => $this->node->id, 'name' => 'natnet', 'sdn_zone' => 'natnet']);
    // Bridges Proxmox leaves out of its list can work, so only Convoy's own count as gone.
    $bridge = NetworkInterface::create(['node_id' => $this->node->id, 'name' => 'vmbr9']);
    $listed = [['iface' => 'natnet', 'type' => 'vnet', 'active' => 1]];
    Http::fake([
        '*/api2/json/cluster/resources' => Http::response(['data' => pollStatusPayload()], 200),
        '*/network?*' => function () use (&$listed) {
            return Http::response(['data' => $listed], 200);
        },
    ]);
    $refusal = fn () => Validator::make(['id' => $nat->id], ['id' => new NetworkInterfaceExistsOnNode])->errors()->first('id');

    $this->service->handle($this->node);
    expect($nat->refresh()->is_missing)->toBeFalse()->and($refusal())->toBe('');

    $listed = [['iface' => 'vmbr0', 'type' => 'bridge', 'active' => 1]];
    $this->service->handle($this->node);

    expect($nat->refresh()->is_missing)->toBeTrue()
        ->and($bridge->refresh()->is_missing)->toBeFalse()
        ->and($refusal())->toContain('no longer in Proxmox');
});

it('does not call a stopped guest running while a backup of it is made', function (?PowerState $before, string $qmpStatus, PowerState $after): void {
    $server = Server::factory()->create(['node_id' => $this->node->id, 'vmid' => 101]);
    if ($before !== null) {
        app(GuestStateCache::class)->observe($server, $before);
    }
    Http::fake([
        '*/cluster/resources*' => Http::response(['data' => [[...guestRow(101, 'running', $this->node->name), 'lock' => 'backup']]]),
        '*/qemu/101/status/current' => Http::response(['data' => [
            'status' => 'running', 'qmpstatus' => $qmpStatus, 'lock' => 'backup', 'uptime' => 5, 'cpu' => 0, 'maxmem' => 1024, 'mem' => 0,
        ]]),
        '*' => Http::response(['data' => []]),
    ]);

    $this->travel(5)->seconds();
    $this->service->handle($this->node);

    expect(app(GuestStateCache::class)->stateFor($server))->toBe($after);

    // Only asked about when it isn't clear.
    expect(collect(Http::recorded())->filter(fn (array $pair) => str_ends_with($pair[0]->url(), '/status/current')))
        ->toHaveCount($before === PowerState::RUNNING ? 0 : 1);
})->with([
    'it was off' => [PowerState::STOPPED, 'prelaunch', PowerState::STOPPED],
    'nobody knew' => [null, 'prelaunch', PowerState::STOPPED],
    'somebody started it since' => [PowerState::STOPPED, 'running', PowerState::RUNNING],
    'it was running' => [PowerState::RUNNING, 'running', PowerState::RUNNING],
]);
