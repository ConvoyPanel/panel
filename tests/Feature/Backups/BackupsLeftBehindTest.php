<?php

use App\Data\Server\Migration\MigrationCandidateData;
use App\Models\Backup;
use App\Models\Cluster;
use App\Models\Node;
use App\Models\Storage;
use App\Models\User;
use App\Services\Servers\ServerMigrationService;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    [, , $server] = createServerModel();
    $this->server = $server;
    $this->east = $server->node;
    $this->west = Node::factory()->create(['display_name' => 'us-west']);
});

/** A backup taken on `us-west`, on a storage that the given nodes have. */
function backupOnWest(array $storage, bool $isOnEast = false): Backup
{
    $storage = Storage::factory()->create(['pve_content' => 'backup', ...$storage]);
    test()->west->storages()->attach($storage);

    if ($isOnEast) {
        test()->east->storages()->attach($storage);
    }

    return Backup::factory()->for(test()->server)->create([
        'storage_id' => $storage->id,
        'node_id' => test()->west->id,
        'is_locked' => false,
    ]);
}

it('says that a backup stayed behind when its server moved, and on which node to staff', function (): void {
    $local = backupOnWest(['is_pve_shared' => false]);
    $clusterLocal = backupOnWest(['is_pve_shared' => false], isOnEast: true);
    $shared = backupOnWest(['is_pve_shared' => true], isOnEast: true);
    $here = Backup::factory()->for($this->server)->create(['storage_id' => $this->server->storage_id, 'node_id' => $this->east->id]);

    $list = fn (User $user) => collect($this->actingAs($user)
        ->getJson("/api/client/v1/servers/{$this->server->uuid}/backups")
        ->assertOk()
        ->json('data'));

    expect($list(admin())->pluck('left_on_node', 'uuid')->all())->toEqual([
        $local->uuid => 'us-west',
        $clusterLocal->uuid => 'us-west',
        $shared->uuid => null,
        $here->uuid => null,
    ])
        ->and($list($this->server->user)->pluck('is_left_behind', 'uuid')->all())->toEqual([
            $local->uuid => true,
            $clusterLocal->uuid => true,
            $shared->uuid => false,
            $here->uuid => false,
        ])
        ->and($list($this->server->user)->pluck('left_on_node')->filter()->all())->toBe([]);
});

it('knows a share or a backup server that both nodes use', function (string $type, ?string $target, bool $isReadable): void {
    $backup = backupOnWest(['pve_type' => $type, 'remote_target' => $target]);
    $this->east->storages()->attach(Storage::factory()->create([
        'pve_type' => $type,
        'remote_target' => 'nas.example.com/backups',
        'pve_content' => 'backup',
    ]));

    expect($backup->leftOnNode() === null)->toBe($isReadable);
})->with([
    'the same share' => ['nfs', 'nas.example.com/backups', true],
    'the same backup server' => ['pbs', 'nas.example.com/backups', true],
    'another folder' => ['nfs', 'nas.example.com/other', false],
    'not known yet' => ['nfs', null, false],
]);

it('counts the backups a move leaves behind', function (): void {
    $cluster = Cluster::factory()->create();
    Node::query()->whereKey([$this->west->id, $this->east->id])->update(['cluster_id' => $cluster->id]);
    $this->server->update(['node_id' => $this->west->id]);
    $this->west->storages()->attach($this->server->storage_id);

    backupOnWest(['is_pve_shared' => false]);
    backupOnWest(['is_pve_shared' => false], isOnEast: true);
    backupOnWest(['is_pve_shared' => true], isOnEast: true);
    // Nothing is lost with one that failed or whose file is gone.
    backupOnWest(['is_pve_shared' => false])->update(['error_code' => 'other']);
    backupOnWest(['is_pve_shared' => false])->update(['missing_since' => now()]);

    Http::fake([
        '*/migrate' => Http::response(['data' => ['running' => 1, 'allowed_nodes' => [$this->east->name], 'local_disks' => [], 'local_resources' => []]]),
        '*' => Http::response(['data' => []]),
    ]);

    $candidates = collect(app(ServerMigrationService::class)->plan($this->server->fresh())->candidates);

    expect($candidates->firstWhere(fn (MigrationCandidateData $candidate) => $candidate->nodeId === $this->east->id)->backupsLeftBehind)->toBe(2);
});
