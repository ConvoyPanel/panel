<?php

use App\Enums\Audit\AuditEvent;
use App\Exceptions\Service\Backup\BackupDeletionRefusedException;
use App\Jobs\Backup\BatchPurgeServerBackupsJob;
use App\Jobs\Backup\DeleteBackupJob;
use App\Jobs\Backup\StopRunningBackupJob;
use App\Jobs\Backup\WaitUntilBackupIsDeletedJob;
use App\Jobs\Server\MonitorBackupRestorationJob;
use App\Models\AuditLog;
use App\Models\Backup;
use App\Models\Node;
use App\Models\Storage;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;

/*
 * Restoring and deleting the archive a backup stands for, on a file storage and on a Proxmox
 * Backup Server, whose archives are named by a path: `vm/<vmid>/<time>`.
 */

const SNAPSHOT = 'vm/100/2026-12-17T03:00:05Z';

const GUEST_UUID = '11fe2c20-4b5e-48b5-bc59-83a7ce139fbd';

beforeEach(function () {
    Sleep::fake();
    [$this->user, $this->node, $this->server] = createServerModel();
    $this->server->update(['vmid' => 100, 'smbios_uuid' => GUEST_UUID]);

    $this->storage = Storage::factory()->create([
        'name' => 'pbs',
        'pve_type' => 'pbs',
        'is_pve_shared' => true,
        'pve_content' => 'backup',
    ]);
    $this->node->storages()->attach($this->storage);

    $this->backup = Backup::factory()->for($this->server)->create([
        'storage_id' => $this->storage->id,
        'file_name' => SNAPSHOT,
        'size' => 32 * 1024 ** 3,
        'is_locked' => false,
        'created_at' => '2026-12-17 03:00:02',
        'completed_at' => '2026-12-17 03:02:00',
    ]);
    $this->url = "/api/client/servers/{$this->server->uuid}/backups/{$this->backup->uuid}";
});

afterEach(fn () => Sleep::fake(false));

/**
 * A node, or several, each with its own archives per storage. Deleting one takes it off the list,
 * unless the task is told to fail.
 *
 * @param  array<string, array<string, list<string>|string>>  $nodes  by node and storage name; a
 *                                                                    string is why it can't be read
 */
function fakeArchives(array $nodes, string $deleteExit = 'OK', string $config = '', array $overrides = []): object
{
    $state = (object) ['nodes' => $nodes, 'deleted' => [], 'extracted' => [], 'protected' => []];

    Http::fake($overrides + [
        ...fakeRestorePreflight(),
        '*/status/current' => Http::response(file_get_contents(base_path('tests/Fixtures/Repositories/Server/GetStoppedServerStatusData.json'))),
        '*/content?content=backup*' => function (Request $request) use ($state) {
            preg_match('#/nodes/([^/]+)/storage/([^/]+)/content#', $request->url(), $matches);
            [, $node, $storage] = array_map(rawurldecode(...), $matches);
            $archives = $state->nodes[$node][$storage] ?? "storage '{$storage}' does not exist";

            if (is_string($archives)) {
                return Http::response(['data' => null, 'message' => $archives], 500);
            }

            return Http::response(['data' => array_map(fn (string $name) => [
                'volid' => "{$storage}:backup/{$name}",
                'format' => 'pbs-vm',
                'size' => 32 * 1024 ** 3,
                'ctime' => strtotime(str_replace('vm/100/', '', $name)) ?: 0,
                'vmid' => 100,
                ...in_array("{$storage}:backup/{$name}", $state->protected, true) ? ['protected' => 1] : [],
            ], $archives)]);
        },
        '*/storage/*/content/*' => function (Request $request) use ($state, $deleteExit) {
            preg_match('#/nodes/([^/]+)/storage/([^/]+)/content/(.+)$#', $request->url(), $matches);
            [, $node, $storage, $volume] = array_map(rawurldecode(...), $matches);

            if ($request->method() === 'PUT') {
                $state->protected = $request['protected'] ? [...$state->protected, $volume] : array_values(array_diff($state->protected, [$volume]));

                return Http::response(['data' => null]);
            }

            $deleteExit = in_array($volume, $state->protected, true) ? 'cannot remove protected snapshot' : $deleteExit;
            $state->deleted[] = "{$node} {$volume}";

            if ($deleteExit === 'OK') {
                $state->nodes[$node][$storage] = array_values(array_diff(
                    $state->nodes[$node][$storage],
                    [substr($volume, strlen("{$storage}:backup/"))],
                ));
            }

            return Http::response(['data' => 'UPID:delete']);
        },
        '*/tasks/*/status' => Http::response(taskStatusFixture(['type' => 'imgdel', 'exitstatus' => $deleteExit])),
        '*/vzdump/extractconfig*' => function (Request $request) use ($state, $config) {
            $state->extracted[] = $request['volume'];

            return $config === '' ? fakeRestorePreflight()['*/vzdump/extractconfig*']() : Http::response(['data' => $config]);
        },
        '*' => Http::response(['data' => 'UPID:other']),
    ]);

    return $state;
}

describe('deleting', function () {
    it('deletes the snapshot by its whole path, and nothing else', function () {
        $state = fakeArchives([$this->node->name => ['pbs' => [SNAPSHOT, 'vm/100/2026-12-17T03:00:04Z']]]);

        $this->actingAs($this->user)->deleteJson($this->url)->assertNoContent();

        expect($state->deleted)->toBe([$this->node->name.' pbs:backup/'.SNAPSHOT])
            ->and($state->nodes[$this->node->name]['pbs'])->toBe(['vm/100/2026-12-17T03:00:04Z'])
            ->and($this->backup->fresh())->toBeNull();
    });

    it('keeps the backup when Proxmox refuses, and says why', function () {
        fakeArchives([$this->node->name => ['pbs' => [SNAPSHOT]]], deleteExit: 'proxmox-backup-client failed: Error: cannot remove protected snapshot');

        $this->actingAs($this->user)->deleteJson($this->url)
            ->assertConflict()
            ->assertJsonPath('code', 'backup_deletion_refused')
            ->assertJsonPath('message', "Proxmox didn't delete the backup: proxmox-backup-client failed: Error: cannot remove protected snapshot");

        expect($this->backup->fresh())->not->toBeNull()
            ->and(AuditLog::query()->where('event', AuditEvent::SERVER_BACKUP_DELETED)->exists())->toBeFalse();
    });

    it('leaves a slow one to the queue', function () {
        fakeArchives([$this->node->name => ['pbs' => [SNAPSHOT]]], 'busy', overrides: [
            '*/tasks/*/status' => Http::response(taskStatusFixture(['status' => 'running', 'exitstatus' => null])),
        ]);

        $this->actingAs($this->user)->deleteJson($this->url)->assertNoContent();

        expect($this->backup->fresh())->not->toBeNull();
        Queue::assertPushed(WaitUntilBackupIsDeletedJob::class, fn ($job) => $job->backup->is($this->backup)
            && $job->upid === 'UPID:delete' && $job->nodeId === $this->node->id);
    });

    it('drops the record of one that is already gone', function (array|string $archives) {
        $state = fakeArchives([$this->node->name => ['pbs' => $archives]]);

        $this->actingAs($this->user)->deleteJson($this->url)->assertNoContent();

        expect($state->deleted)->toBe([])->and($this->backup->fresh())->toBeNull();
    })->with([
        'deleted outside Convoy' => [[]],
        'on a storage that no longer exists' => ["storage 'pbs' does not exist"],
    ]);

    it('refuses while the storage cannot be read', function () {
        fakeArchives([$this->node->name => ['pbs' => "error listing snapshots - 500 Can't connect to 192.0.2.4:8007"]]);

        $this->actingAs($this->user)->deleteJson($this->url)
            ->assertConflict()
            ->assertJsonPath('code', 'backup_storage_unavailable');

        expect($this->backup->fresh())->not->toBeNull();
    });

    it('deletes a file the server left on the node it moved from', function () {
        $old = Node::factory()->create(['name' => 'old']);
        $this->storage->update(['name' => 'local', 'pve_type' => 'dir', 'is_pve_shared' => false]);
        $old->storages()->attach($this->storage);
        $state = fakeArchives([$this->node->name => ['local' => []], 'old' => ['local' => [SNAPSHOT]]]);

        $this->actingAs($this->user)->deleteJson($this->url)->assertNoContent();

        expect($state->deleted)->toBe(['old local:backup/'.SNAPSHOT])->and($this->backup->fresh())->toBeNull();
    });
});

describe('deleting one that still runs', function () {
    beforeEach(fn () => $this->backup->update(['file_name' => null, 'completed_at' => null]));

    it('is refused, for the customer and for an administrator', function () {
        $state = fakeArchives([$this->node->name => ['pbs' => []]]);

        $this->actingAs($this->user)->deleteJson($this->url)
            ->assertConflict()
            ->assertJsonPath('code', 'backup_in_progress');
        $this->actingAs(User::factory()->create(['is_root_admin' => true]))
            ->deleteJson("/api/admin/backups/{$this->backup->uuid}")
            ->assertConflict();

        expect($this->backup->fresh())->not->toBeNull()->and($state->deleted)->toBe([]);
    });

    it('stops it when the whole server goes', function () {
        $stopped = [];
        fakeArchives([$this->node->name => ['pbs' => []]], overrides: [
            '*/tasks?*' => function () use (&$stopped) {
                return Http::response(['data' => $stopped === [] ? [
                    ['upid' => 'UPID:backup', 'node' => 'node', 'pid' => 1, 'pstart' => 1, 'starttime' => 1, 'type' => 'vzdump', 'id' => '100', 'user' => 'root@pam', 'status' => 'RUNNING'],
                    ['upid' => 'UPID:done', 'node' => 'node', 'pid' => 1, 'pstart' => 1, 'starttime' => 1, 'endtime' => 2, 'type' => 'vzdump', 'id' => '100', 'user' => 'root@pam', 'status' => 'OK'],
                ] : []]);
            },
            '*/tasks/*' => function (Request $request) use (&$stopped) {
                $stopped[] = $request->method().' '.rawurldecode(basename($request->url()));

                return Http::response(['data' => null]);
            },
        ]);

        [$purge, $batch] = (new BatchPurgeServerBackupsJob($this->server))->withFakeBatch();
        $purge->handle();
        $stop = $batch->added[0]->withFakeQueueInteractions();
        expect($stop)->toBeInstanceOf(StopRunningBackupJob::class);

        [$stop, $batch] = $stop->withFakeBatch();
        app()->call([$stop, 'handle']);
        $stop->assertReleased();
        expect($stopped)->toBe(['DELETE UPID:backup']);

        // The job that follows the backup records that it was stopped, and nothing is left to do.
        $this->backup->update(['completed_at' => now(), 'error_code' => 'other']);
        $stop->backup->refresh();
        app()->call([$stop, 'handle']);
        expect($batch->added)->toBe([]);
    });

    it('deletes the archive when it finished before it could be stopped', function () {
        fakeArchives([$this->node->name => ['pbs' => [SNAPSHOT]]], overrides: ['*/tasks?*' => Http::response(['data' => []])]);
        $this->backup->update(['file_name' => SNAPSHOT, 'completed_at' => now()]);

        [$stop, $batch] = (new StopRunningBackupJob($this->backup))->withFakeBatch();
        app()->call([$stop, 'handle']);

        expect($batch->added[0])->toBeInstanceOf(DeleteBackupJob::class);
    });
});

describe('locking', function () {
    it('protects the archive in Proxmox, and unlocking takes that back', function () {
        $state = fakeArchives([$this->node->name => ['pbs' => [SNAPSHOT]]]);

        $this->actingAs($this->user)->patchJson($this->url, ['is_locked' => true])->assertOk();
        expect($state->protected)->toBe(['pbs:backup/'.SNAPSHOT])->and($this->backup->fresh()->is_locked)->toBeTrue();

        $this->patchJson($this->url, ['is_locked' => false])->assertOk();
        expect($state->protected)->toBe([])->and($this->backup->fresh()->is_locked)->toBeFalse();

        $this->deleteJson($this->url)->assertNoContent();
        expect($this->backup->fresh())->toBeNull();
    });

    it('does not say locked when Proxmox refused', function () {
        fakeArchives([$this->node->name => ['pbs' => [SNAPSHOT]]], overrides: [
            '*/storage/*/content/*' => Http::response(['data' => null, 'message' => 'permission check failed'], 500),
        ]);

        $this->actingAs($this->user)->patchJson($this->url, ['is_locked' => true])
            ->assertConflict()
            ->assertJsonPath('code', 'backup_protection_refused');

        expect($this->backup->fresh()->is_locked)->toBeFalse();
    });

    it('still locks in Convoy on a storage that has no protection', function () {
        fakeArchives([$this->node->name => ['pbs' => [SNAPSHOT]]], overrides: [
            '*/storage/*/content/*' => Http::response(['data' => null, 'message' => "attribute 'protected' is not supported for storage type 'vault'"], 500),
        ]);

        $this->actingAs($this->user)->patchJson($this->url, ['is_locked' => true])->assertOk();

        expect($this->backup->fresh()->is_locked)->toBeTrue();
    });
});

describe('deleting with the server', function () {
    it('takes locked backups along', function () {
        $this->backup->update(['is_locked' => true]);
        $state = fakeArchives([$this->node->name => ['pbs' => [SNAPSHOT]]]);
        $state->protected = ['pbs:backup/'.SNAPSHOT];

        [$job, $batch] = (new DeleteBackupJob($this->backup))->withFakeBatch();
        app()->call([$job, 'handle']);
        app()->call([$batch->added[0], 'handle']);

        expect($this->backup->fresh())->toBeNull()->and($state->nodes[$this->node->name]['pbs'])->toBe([]);
    });

    it('fails with the reason when Proxmox refuses', function () {
        fakeArchives([$this->node->name => ['pbs' => [SNAPSHOT]]], deleteExit: 'cannot remove protected snapshot');

        [$job, $batch] = (new DeleteBackupJob($this->backup))->withFakeBatch();
        app()->call([$job, 'handle']);
        $wait = $batch->added[0];
        $wait->withFakeQueueInteractions();
        app()->call([$wait, 'handle']);

        $wait->assertFailedWith(BackupDeletionRefusedException::class);
        expect($this->backup->fresh())->not->toBeNull();
    });

    it('drops the record once the archive is gone', function () {
        fakeArchives([$this->node->name => ['pbs' => [SNAPSHOT]]]);

        [$job, $batch] = (new DeleteBackupJob($this->backup))->withFakeBatch();
        app()->call([$job, 'handle']);
        app()->call([$batch->added[0], 'handle']);

        expect($this->backup->fresh())->toBeNull();
    });

    it('passes over a backup whose storage no longer exists', function () {
        $state = fakeArchives([$this->node->name => []]);

        [$job, $batch] = (new DeleteBackupJob($this->backup))->withFakeBatch();
        app()->call([$job, 'handle']);

        expect($this->backup->fresh())->toBeNull()
            ->and($batch->added)->toBe([])
            ->and($state->deleted)->toBe([]);
    });
});

describe('restoring', function () {
    it('names the snapshot by its whole path', function () {
        $state = fakeArchives([$this->node->name => ['pbs' => [SNAPSHOT, 'vm/100/2026-12-17T03:00:04Z']]]);

        $this->actingAs($this->user)->postJson("{$this->url}/restore")->assertNoContent();

        expect($state->extracted)->toBe(['pbs:backup/'.SNAPSHOT]);
        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && str_ends_with($request->url(), '/qemu')
            && $request['archive'] === 'pbs:backup/'.SNAPSHOT);
        Queue::assertPushed(MonitorBackupRestorationJob::class);
    });

    it('finds it on the other name a new node has for the same backup server', function () {
        $new = Node::factory()->create(['name' => 'new']);
        $other = Storage::factory()->create(['name' => 'backups', 'pve_type' => 'pbs', 'is_pve_shared' => true, 'pve_content' => 'backup']);
        $new->storages()->attach([$other->id, $this->server->storage_id]);
        $this->server->update(['node_id' => $new->id, 'vmid' => 207]);
        $state = fakeArchives([
            'new' => ['backups' => [SNAPSHOT]],
            $this->node->name => ['pbs' => [SNAPSHOT]],
        ]);

        $this->actingAs($this->user)->postJson("{$this->url}/restore")->assertNoContent();

        expect($state->extracted)->toBe(['backups:backup/'.SNAPSHOT]);
        // The archive keeps the VMID the server had when it was taken.
        Http::assertSent(fn (Request $request) => str_contains($request->url(), 'vmid=100'));
    });

    it('says when it is on the node the server moved from, and when it is gone', function (bool $isThere, string $code) {
        $new = Node::factory()->create(['name' => 'new']);
        $this->server->update(['node_id' => $new->id]);
        fakeArchives([$this->node->name => ['pbs' => $isThere ? [SNAPSHOT] : []]]);

        $this->actingAs($this->user)->postJson("{$this->url}/restore")
            ->assertConflict()
            ->assertJsonPath('code', $code);

        Queue::assertNotPushed(MonitorBackupRestorationJob::class);
    })->with([
        'elsewhere' => [true, 'backup_elsewhere'],
        'gone' => [false, 'backup_missing'],
    ]);

    it('says when the node does not have the key of an encrypted one', function () {
        fakeArchives([], overrides: [
            '*/content?content=backup*' => Http::response(['data' => [[
                'volid' => 'pbs:backup/'.SNAPSHOT, 'format' => 'pbs-vm', 'size' => 32 * 1024 ** 3, 'ctime' => 1, 'vmid' => 100,
                'encrypted' => '4d:2f:01',
            ]]]),
            '*/vzdump/extractconfig*' => Http::response(['data' => null, 'message' => 'proxmox-backup-client failed: Error: missing key - manifest was created with key 4d:2f:01'], 500),
        ]);

        $this->actingAs($this->user)->postJson("{$this->url}/restore")
            ->assertConflict()
            ->assertJsonPath('code', 'backup_key_missing');
    });
});

describe('a backup from before archive names were read on a backup server', function () {
    beforeEach(fn () => $this->backup->update(['file_name' => null, 'size' => 0]));

    it('is found by its guest and time', function () {
        $state = fakeArchives([$this->node->name => ['pbs' => [SNAPSHOT, 'vm/100/2026-12-16T03:00:05Z']]], config: 'smbios1: uuid='.GUEST_UUID.",manufacturer=x\n");

        $this->actingAs($this->user)->deleteJson($this->url)->assertNoContent();

        expect($state->deleted)->toBe([$this->node->name.' pbs:backup/'.SNAPSHOT])
            ->and($this->backup->fresh())->toBeNull();
    });

    it('is not guessed at', function (array $archives, string $uuid) {
        $state = fakeArchives([$this->node->name => ['pbs' => $archives]], config: "smbios1: uuid={$uuid}\n");

        $this->actingAs($this->user)->postJson("{$this->url}/restore")->assertConflict()->assertJsonPath('code', 'backup_missing');

        expect($state->deleted)->toBe([])->and($this->backup->fresh()->file_name)->toBeNull();
    })->with([
        'two in the same minutes' => [[SNAPSHOT, 'vm/100/2026-12-17T03:01:05Z'], GUEST_UUID],
        'VM 100 of another node' => [[SNAPSHOT], '99999999-4b5e-48b5-bc59-83a7ce139fbd'],
        'none from that time' => [['vm/100/2026-12-16T03:00:05Z'], GUEST_UUID],
    ]);

    it('does not take the archive of another backup', function () {
        Backup::factory()->for($this->server)->create(['storage_id' => $this->storage->id, 'file_name' => SNAPSHOT]);
        $state = fakeArchives([$this->node->name => ['pbs' => [SNAPSHOT]]], config: 'smbios1: uuid='.GUEST_UUID."\n");

        $this->actingAs($this->user)->deleteJson($this->url)->assertNoContent();

        expect($state->deleted)->toBe([]);
    });
});
