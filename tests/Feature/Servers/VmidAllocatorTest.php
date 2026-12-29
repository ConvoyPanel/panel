<?php

use App\Enums\Server\DeploymentStatus;
use App\Enums\Server\DeploymentType;
use App\Exceptions\Proxmox\NextVMIDRetrievalException;
use App\Exceptions\Service\Server\Allocation\NoUniqueVmidException;
use App\Models\Cluster;
use App\Models\Node;
use App\Models\Server;
use App\Models\ServerMigrationTransfer;
use App\Models\VmidScope;
use App\Services\Proxmox\Cluster\ProxmoxResourceClient;
use App\Services\Proxmox\Node\ProxmoxAllocationClient;
use App\Services\Servers\ServerCreationService;
use App\Services\Servers\VmidAllocator;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Fakes Proxmox: `nextid` answers NEXTID and the cluster has guests GUESTS.
 *
 * @param  list<int>  $guests
 */
function fakeVmids(int $nextid, array $guests = []): void
{
    Http::fake([
        '*/cluster/nextid*' => Http::response(['data' => $nextid]),
        '*/cluster/resources*' => Http::response(['data' => array_map(
            fn (int $vmid) => ['id' => "qemu/{$vmid}", 'type' => 'qemu', 'vmid' => $vmid, 'node' => 'pve'],
            $guests,
        )]),
    ]);
}

function vmids(): VmidAllocator
{
    return app(VmidAllocator::class);
}

/**
 * A VMID for a server on NODE, and the server, as a creation makes them: the
 * row is what keeps the VMID from being handed out again.
 */
function createWithVmid(Node $node): int
{
    $vmid = vmids()->allocate($node);
    $uuid = app(ServerCreationService::class)->generateUniqueUuidCombo();
    Server::factory()->create([
        'uuid' => $uuid,
        'uuid_short' => substr($uuid, 0, 8),
        'node_id' => $node->id,
        'vmid' => $vmid,
    ]);

    return $vmid;
}

it('starts at Proxmox\'s nextid and skips every VMID a guest has', function (): void {
    fakeVmids(100, [100, 101, 102, 104]);
    $node = Node::factory()->create();

    expect(vmids()->allocate($node))->toBe(103)
        ->and(vmids()->allocate($node))->toBe(105);
});

it('skips the VMIDs the panel has given servers whose guests don\'t exist yet', function (): void {
    fakeVmids(100);
    [, $node, $server] = createServerModel();
    $server->forceFill(['vmid' => 100])->save();

    expect(vmids()->allocate($node))->toBe(101);
});

it('never hands out a VMID twice, even once its server is gone', function (): void {
    fakeVmids(100);
    $node = Node::factory()->create();

    $first = vmids()->allocate($node);

    // The server was deleted and its guest destroyed: Proxmox would offer the VMID again.
    expect(vmids()->allocate($node))->toBe($first + 1);
});

it('hands out VMIDs from a range when the scope has one', function (): void {
    fakeVmids(100);
    $node = Node::factory()->create();
    vmids()->scopeRow($node)->update(['range_start' => 10000, 'range_end' => 10001]);

    expect(createWithVmid($node))->toBe(10000)
        ->and(createWithVmid($node))->toBe(10001)
        ->and(fn () => vmids()->allocate($node))->toThrow(NoUniqueVmidException::class, 'Every VMID from 10000 to 10001 is taken.');
});

it('reuses a range\'s VMIDs that came free once the top of it is used up', function (): void {
    fakeVmids(100);
    [, $node, $server] = createServerModel();
    vmids()->scopeRow($node)->update(['range_start' => 10000, 'range_end' => 10002]);
    $server->forceFill(['vmid' => 10001])->save();

    // 10000, then past the server's 10001 to 10002.
    expect(createWithVmid($node))->toBe(10000)
        ->and(createWithVmid($node))->toBe(10002);

    // The server is deleted: 10001 comes free, and the counter is past the end.
    $server->delete();

    expect(vmids()->allocate($node))->toBe(10001);
});

/*
 * The counter is the range's. One left above a new range made every VMID in it unusable, and
 * one left at 9005 by a range that was cleared kept the node on 9005 and up for good.
 */
it('starts a new range from its lowest free VMID', function (): void {
    fakeVmids(100, [200]);
    $node = Node::factory()->create();
    vmids()->scopeRow($node)->update(['next_vmid' => 9005]);

    vmids()->setRange($node, 200, 210);
    expect(vmids()->allocate($node))->toBe(201);

    vmids()->setRange($node, null, null);
    expect(vmids()->allocate($node))->toBe(100);
});

it('keeps counting when a range is saved unchanged', function (): void {
    fakeVmids(100);
    $node = Node::factory()->create();
    vmids()->setRange($node, 200, 210);
    vmids()->allocate($node);

    vmids()->setRange($node, 200, 210);

    expect(vmids()->allocate($node))->toBe(201);
});

it('refuses a VMID the caller chose once another creation has it', function (): void {
    [, $node, $server] = createServerModel();
    $server->forceFill(['vmid' => 151])->save();

    expect(vmids()->claim($node, 152))->toBe(152)
        ->and(fn () => vmids()->claim($node, 151))->toThrow(NoUniqueVmidException::class, 'VMID 151 is taken.');
});

it('shares one sequence between the nodes of a cluster', function (): void {
    fakeVmids(100);
    $cluster = Cluster::factory()->create();
    $first = Node::factory()->create(['cluster_id' => $cluster->id]);
    $second = Node::factory()->create(['cluster_id' => $cluster->id]);

    expect(vmids()->allocate($first))->toBe(100)
        ->and(vmids()->allocate($second))->toBe(101)
        ->and(VmidScope::query()->count())->toBe(1);
});

it('gives standalone nodes a sequence each', function (): void {
    fakeVmids(100);
    $first = Node::factory()->create(['cluster_id' => Cluster::factory()->standalone()->create()->id]);
    $second = Node::factory()->create();

    expect(vmids()->allocate($first))->toBe(100)
        ->and(vmids()->allocate($second))->toBe(100);
});

/*
 * Two creations at once: the second one's pick has to wait for the first one's transaction, or
 * both read the same counter. A second connection stands in for the other worker, holding the
 * scope's lock the way an allocation in progress does.
 */
it('waits for an allocation in progress in the same scope', function (): void {
    fakeVmids(100);
    $node = Node::factory()->create();
    $other = Node::factory()->create();

    config(['database.connections.vmid_lock' => config('database.connections.'.config('database.default'))]);
    $worker = DB::connection('vmid_lock');
    $worker->beginTransaction();
    $worker->select('SELECT pg_advisory_xact_lock(?, ?)', [0x564D494E, $node->id]);

    try {
        DB::statement("SET LOCAL lock_timeout = '300ms'");

        // Another scope is not held up.
        expect(vmids()->allocate($other))->toBe(100);

        DB::beginTransaction();
        expect(fn () => vmids()->allocate($node))->toThrow(QueryException::class, 'lock timeout');
        DB::rollBack();
    } finally {
        $worker->rollBack();
        DB::purge('vmid_lock');
    }

    // Once the other worker is done, the pick goes ahead.
    expect(vmids()->allocate($node))->toBe(100);
});

it('moves a server whose VMID was taken to a new one', function (): void {
    fakeVmids(100, [100, 101]);
    [, , $server] = createServerModel();
    $server->forceFill(['vmid' => 101])->save();

    $vmid = vmids()->reassign($server);

    expect($vmid)->toBe(102)
        ->and($server->fresh()->vmid)->toBe(102);
});

it('shows and sets the range for a node\'s whole cluster', function (): void {
    $cluster = Cluster::factory()->create(['name' => 'east']);
    $node = Node::factory()->create(['cluster_id' => $cluster->id]);
    $sibling = Node::factory()->create(['cluster_id' => $cluster->id]);

    $this->actingAs(admin())
        ->putJson("/api/admin/nodes/{$node->id}/vmids", ['range_start' => 10000, 'range_end' => 19999])
        ->assertOk()
        ->assertJsonPath('data.scope', 'cluster')
        ->assertJsonPath('data.cluster_name', 'east')
        ->assertJsonPath('data.range_start', 10000);

    $this->actingAs(admin())
        ->getJson("/api/admin/nodes/{$sibling->id}/vmids")
        ->assertOk()
        ->assertJsonPath('data.range_end', 19999);
});

it('clears the range', function (): void {
    $node = Node::factory()->create();
    vmids()->scopeRow($node)->update(['range_start' => 10000, 'range_end' => 19999]);

    $this->actingAs(admin())
        ->putJson("/api/admin/nodes/{$node->id}/vmids", ['range_start' => null, 'range_end' => null])
        ->assertOk()
        ->assertJsonPath('data.scope', 'node')
        ->assertJsonPath('data.range_start', null);
});

it('refuses a range Proxmox can\'t use or that ends before it starts', function (array $range, string $field): void {
    $node = Node::factory()->create();

    $this->actingAs(admin())
        ->putJson("/api/admin/nodes/{$node->id}/vmids", $range)
        ->assertJsonValidationErrors($field);
})->with([
    'below 100' => [['range_start' => 99, 'range_end' => null], 'range_start'],
    'above Proxmox\'s highest' => [['range_start' => null, 'range_end' => 1000000000], 'range_end'],
    'backwards' => [['range_start' => 20000, 'range_end' => 10000], 'range_end'],
]);

it('finds a guest in the cluster by VMID, with its lock', function (): void {
    Http::fake(['*/cluster/resources*' => Http::response(['data' => [
        ['id' => 'qemu/100', 'type' => 'qemu', 'vmid' => 100, 'name' => 'web', 'node' => 'pve'],
        ['id' => 'lxc/101', 'type' => 'lxc', 'vmid' => 101, 'name' => 'ct', 'node' => 'pve', 'lock' => 'create'],
    ]])]);
    $client = app(ProxmoxResourceClient::class)->setNode(Node::factory()->create());

    expect($client->getGuestIds())->toBe([100, 101])
        ->and($client->getGuest(101))->toMatchArray(['name' => 'ct', 'lock' => 'create'])
        ->and($client->getGuest(102))->toBeNull();
});

it('tells a VMID that is taken from a node that failed, whatever Proxmox calls it', function (array $body, int $status, ?bool $available): void {
    Http::fake(['*/cluster/nextid*' => Http::response($body, $status)]);
    $client = app(ProxmoxAllocationClient::class)->setNode(Node::factory()->create());

    if ($available === null) {
        expect(fn () => $client->isVMIDAvailable(128))->toThrow(NextVMIDRetrievalException::class);
    } else {
        expect($client->isVMIDAvailable(128))->toBe($available);
    }
})->with([
    'up to Proxmox VE 9.2' => [['errors' => ['vmid' => 'VM 128 already exists']], 400, false],
    'from Proxmox VE 9.3' => [['errors' => ['vmid' => 'guest ID 128 is already in use']], 400, false],
    'free' => [['data' => 128], 200, true],
    'a failure' => [['message' => 'cluster not ready - no quorum?'], 500, null],
]);

it('counts the VMID of a migration under way as taken, until it ends', function (): void {
    fakeVmids(125, [125]);
    $node = Node::factory()->create();
    $source = Node::factory()->create();
    $server = Server::factory()->create(['node_id' => $source->id, 'vmid' => 126]);
    $deployment = $server->deployments()->create([
        'type' => DeploymentType::MIGRATE,
        'status' => DeploymentStatus::RUNNING,
        'should_start_on_completion' => false,
        'requested_at' => now(),
    ]);
    ServerMigrationTransfer::create([
        'deployment_id' => $deployment->id,
        'server_id' => $server->id,
        'source_node_id' => $source->id,
        'destination_node_id' => $node->id,
        'source_vmid' => 126,
        'destination_vmid' => 126,
        'destination_storage' => 'local-lvm',
        'was_running' => true,
    ]);

    expect(vmids()->allocate($node))->toBe(127)
        ->and(fn () => vmids()->claim($node, 126))->toThrow(NoUniqueVmidException::class);

    $deployment->forceFill(['status' => DeploymentStatus::FAILED])->save();

    expect(vmids()->claim($node, 126))->toBe(126);
});

it('says which node is not answering instead of naming the VMID', function (): void {
    $node = Node::factory()->create();
    Http::fake(fn () => throw new ConnectionException('cURL error 7: Failed to connect'));

    expect(fn () => vmids()->allocate($node))->toThrow(function (NextVMIDRetrievalException $e) use ($node): void {
        expect($e->getMessage())->toBe("{$node->display_name} isn't answering. Choose another node, or try again later.")
            ->and($e->errorCode())->toBe('node_unreachable');
    });
});
