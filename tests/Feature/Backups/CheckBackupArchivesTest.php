<?php

use App\Jobs\Backup\CheckBackupArchivesJob;
use App\Models\Backup;
use App\Models\Node;
use App\Models\Storage;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

/*
 * The hourly look at whether finished backups still have an archive. A retention rule on a backup
 * server deletes them without the panel hearing of it.
 */

beforeEach(function (): void {
    [$this->user, $this->node, $this->server] = createServerModel();
    $this->server->update(['vmid' => 100, 'smbios_uuid' => '11fe2c20-4b5e-48b5-bc59-83a7ce139fbd']);
    $this->storage = Storage::factory()->create(['name' => 'pbs', 'pve_type' => 'pbs', 'is_pve_shared' => true, 'pve_content' => 'backup']);
    $this->node->storages()->attach($this->storage);
});

function finishedBackup(array $attributes = []): Backup
{
    return Backup::factory()->for(test()->server)->create([
        'storage_id' => test()->storage->id,
        'file_name' => 'vm/100/2026-12-17T03:00:05Z',
        'size' => 100,
        'is_locked' => false,
        'created_at' => '2026-12-17 03:00:02',
        'completed_at' => '2026-12-17 03:02:00',
        ...$attributes,
    ]);
}

/** @param  array<string, list<array<string, mixed>>|string>  $nodes  what each node lists, or why it can't */
function checkArchives(array $nodes): void
{
    Http::fake([
        '*/content?content=backup*' => function (Request $request) use ($nodes) {
            $answer = $nodes[rawurldecode(Str::match('#/nodes/([^/]+)/#', $request->url()))];

            return is_string($answer)
                ? Http::response(['data' => null, 'message' => $answer], 500)
                : Http::response(['data' => array_map(fn (array $archive) => [
                    'volid' => test()->storage->name.':backup/'.$archive['name'],
                    'format' => 'pbs-vm',
                    'size' => 500,
                    'ctime' => strtotime(basename($archive['name'])),
                    'vmid' => 100,
                    ...$archive,
                ], $answer)]);
        },
        '*/vzdump/extractconfig*' => Http::response(['data' => "smbios1: uuid=11fe2c20-4b5e-48b5-bc59-83a7ce139fbd\n"]),
        '*' => Http::response(['data' => null]),
    ]);

    app()->call([new CheckBackupArchivesJob(test()->storage->id), 'handle']);
}

it('marks a backup whose archive is gone, and stops counting it', function (): void {
    $kept = finishedBackup();
    $gone = finishedBackup(['file_name' => 'vm/100/2026-12-16T03:00:05Z', 'created_at' => '2026-12-17 03:00:03']);
    $running = finishedBackup(['file_name' => null, 'completed_at' => null, 'created_at' => '2026-12-17 03:00:04']);

    checkArchives([$this->node->name => [['name' => 'vm/100/2026-12-17T03:00:05Z']]]);

    expect($gone->fresh()->missing_since)->not->toBeNull()
        ->and($kept->fresh()->missing_since)->toBeNull()
        ->and($running->fresh()->missing_since)->toBeNull()
        ->and($this->server->backups()->nonFailed()->pluck('id')->all())->toEqualCanonicalizing([$kept->id, $running->id]);

    $this->actingAs($this->user)->getJson("/api/client/v1/servers/{$this->server->uuid}/backups?sort=created_at")
        ->assertOk()
        ->assertJsonPath('meta.backup_count', 2)
        ->assertJsonPath('data.1.is_missing', true);
});

it('takes the mark off when the archive is back', function (): void {
    $backup = finishedBackup(['missing_since' => now()->subDay()]);

    checkArchives([$this->node->name => [['name' => 'vm/100/2026-12-17T03:00:05Z']]]);

    expect($backup->fresh()->missing_since)->toBeNull();
});

it('marks nothing while a node that may have the archive does not answer', function (): void {
    $this->storage->update(['is_pve_shared' => false]);
    $other = Node::factory()->create(['name' => 'other']);
    $other->storages()->attach($this->storage);
    $backup = finishedBackup();

    checkArchives([$this->node->name => [], 'other' => "error listing snapshots - 500 Can't connect"]);

    expect($backup->fresh()->missing_since)->toBeNull();
});

it('marks nothing when a backup server lists nothing', function (): void {
    // As it does for another user than the one that made the backups.
    $backup = finishedBackup();

    checkArchives([$this->node->name => []]);

    expect($backup->fresh()->missing_since)->toBeNull();
});

it('marks the backups of a backup server that is no longer in Proxmox', function (): void {
    $backup = finishedBackup();

    checkArchives([$this->node->name => "storage 'pbs' does not exist"]);

    expect($backup->fresh()->missing_since)->not->toBeNull();
});

it('asks one node about a shared storage', function (): void {
    Node::factory()->create(['name' => 'other'])->storages()->attach($this->storage);
    finishedBackup();

    checkArchives([$this->node->name => [['name' => 'vm/100/2026-12-17T03:00:05Z']], 'other' => 'not asked']);

    expect(Http::recorded(fn (Request $request) => str_contains($request->url(), 'content=backup')))->toHaveCount(1);
});

it('names a backup from before archive names were read', function (): void {
    $backup = finishedBackup(['file_name' => null, 'size' => 0]);

    checkArchives([$this->node->name => [
        ['name' => 'vm/100/2026-12-17T03:00:05Z'],
        ['name' => 'vm/200/2026-12-17T03:00:05Z', 'vmid' => 200],
    ]]);

    expect($backup->fresh())
        ->file_name->toBe('vm/100/2026-12-17T03:00:05Z')
        ->size->toBe(500)
        ->missing_since->toBeNull();
});

it('leaves one alone that two archives could belong to', function (): void {
    $backup = finishedBackup(['file_name' => null, 'size' => 0]);

    checkArchives([$this->node->name => [
        ['name' => 'vm/100/2026-12-17T03:00:05Z'],
        ['name' => 'vm/100/2026-12-17T03:01:05Z'],
    ]]);

    expect($backup->fresh())->file_name->toBeNull()->missing_since->toBeNull();
});

it('protects the archive of a backup locked before Proxmox was told', function (): void {
    finishedBackup(['is_locked' => true]);

    checkArchives([$this->node->name => [['name' => 'vm/100/2026-12-17T03:00:05Z']]]);

    Http::assertSent(fn (Request $request) => $request->method() === 'PUT' && $request['protected'] === 1);
});

it('checks every storage with backups, each in its own job', function (): void {
    finishedBackup();
    Storage::factory()->create();

    $this->artisan('backups:check-archives')->assertSuccessful();

    Queue::assertPushed(CheckBackupArchivesJob::class, 1);
});

it('records which backup server a storage points to, and that Proxmox deletes backups on it', function (): void {
    $definition = ['storage' => 'pbs', 'type' => 'pbs', 'server' => 'PBS.example.com', 'datastore' => 'main', 'prune-backups' => 'keep-last=3'];
    Http::fake([
        '*/api2/json/storage/pbs' => function () use (&$definition) {
            return Http::response(['data' => $definition]);
        },
        '*/content?content=backup*' => Http::response(['data' => []]),
    ]);
    $check = fn (Storage $storage) => app()->call([new CheckBackupArchivesJob($storage->id), 'handle']);

    // A node on its own that was given the same namespace.
    [, $other] = createServerModel();
    $theirs = Storage::factory()->create(['name' => 'pbs', 'pve_type' => 'pbs', 'pve_content' => 'backup']);
    $other->storages()->attach($theirs);
    $check($this->storage);
    $check($theirs);

    $this->actingAs(User::factory()->create(['is_root_admin' => true]));
    $row = fn (Storage $storage) => collect($this->getJson('/api/admin/storages')->json('data'))->firstWhere('id', $storage->id);

    expect($this->storage->fresh()->remote_target)->toBe('pbs.example.com:8007/main')
        ->and($row($this->storage))
        ->same_datastore_on->toBe([$other->display_name])
        ->retention->toBe('keep-last=3');

    $definition = [...$definition, 'namespace' => 'node-2', 'prune-backups' => 'keep-all=1'];
    $check($theirs);

    expect($row($this->storage)['same_datastore_on'])->toBe([])
        ->and($row($theirs)['retention'])->toBeNull();
});

it('gives two storages of one network share the same target', function (array $config, ?string $target): void {
    Http::fake([
        '*/api2/json/storage/pbs' => Http::response(['data' => ['storage' => 'pbs', ...$config]]),
        '*/content?content=backup*' => Http::response(['data' => []]),
    ]);

    app()->call([new CheckBackupArchivesJob($this->storage->id), 'handle']);

    expect($this->storage->fresh()->remote_target)->toBe($target);
})->with([
    'NFS' => [['type' => 'nfs', 'server' => 'NAS.example.com', 'export' => '/srv/backups/', 'path' => '/mnt/pve/nas'], 'nfs:/nas.example.com/srv/backups'],
    'NFS, another folder of it' => [['type' => 'nfs', 'server' => 'nas.example.com', 'export' => '/srv/backups', 'subdir' => '/west'], 'nfs:/nas.example.com/srv/backups/west'],
    'SMB' => [['type' => 'cifs', 'server' => 'nas.example.com', 'share' => 'backups'], 'cifs:/nas.example.com/backups'],
    'a local disk' => [['type' => 'dir', 'path' => '/var/lib/vz'], null],
]);

it('corrects which node a backup is on, on a storage that each node has for itself', function (): void {
    $other = Node::factory()->create();
    $this->storage->update(['name' => 'local', 'pve_type' => 'dir', 'is_pve_shared' => false]);
    $other->storages()->attach($this->storage);
    $backup = finishedBackup(['node_id' => $this->node->id]);

    checkArchives([$this->node->name => [], $other->name => [['name' => $backup->file_name]]]);

    expect($backup->fresh())->node_id->toBe($other->id)->missing_since->toBeNull()
        ->and($backup->fresh()->leftOnNode()?->id)->toBe($other->id);
});
