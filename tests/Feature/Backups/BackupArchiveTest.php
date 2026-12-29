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

/** The words of a real backup server (4.2) for what it refuses. */
const PROTECTED_REFUSAL = 'proxmox-backup-client failed: Error: failed to delete snapshot - cannot remove protected snapshot';
const GONE_REFUSAL = 'proxmox-backup-client failed: Error: failed to delete snapshot - removing backup snapshot "/srv/pbs/ns/one/vm/100/2026-12-17T03:00:05Z" failed - No such file or directory (os error 2)';
const GROUP_GONE_REFUSAL = 'proxmox-backup-client failed: Error: unable to read "/srv/pbs/ns/one/vm/100/owner" - No such file or directory (os error 2)';

const GUEST_UUID = '11fe2c20-4b5e-48b5-bc59-83a7ce139fbd';

beforeEach(function (): void {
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
    $this->url = "/api/client/v1/servers/{$this->server->uuid}/backups/{$this->backup->uuid}";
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

            $archives = isset($request['vmid']) ? array_filter($archives, fn (string $name) => str_starts_with($name, "vm/{$request['vmid']}/") || ! str_contains($name, '/')) : $archives;

            return Http::response(['data' => array_map(fn (string $name) => [
                'volid' => "{$storage}:backup/{$name}",
                'format' => 'pbs-vm',
                'size' => 32 * 1024 ** 3,
                'ctime' => strtotime(str_replace('vm/100/', '', $name)) ?: 0,
                'vmid' => 100,
                ...in_array("{$storage}:backup/{$name}", $state->protected, true) ? ['protected' => 1] : [],
            ], array_values($archives))]);
        },
        '*/storage/*/content/*' => function (Request $request) use ($state, $deleteExit) {
            preg_match('#/nodes/([^/]+)/storage/([^/]+)/content/(.+)$#', $request->url(), $matches);
            [, $node, $storage, $volume] = array_map(rawurldecode(...), $matches);

            if ($request->method() === 'PUT') {
                $state->protected = $request['protected'] ? [...$state->protected, $volume] : array_values(array_diff($state->protected, [$volume]));

                return Http::response(['data' => null]);
            }

            $deleteExit = in_array($volume, $state->protected, true) ? PROTECTED_REFUSAL : $deleteExit;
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

describe('deleting', function (): void {
    it('deletes the snapshot by its whole path, and nothing else', function (): void {
        $state = fakeArchives([$this->node->name => ['pbs' => [SNAPSHOT, 'vm/100/2026-12-17T03:00:04Z']]]);

        $this->actingAs($this->user)->deleteJson($this->url)->assertNoContent();

        expect($state->deleted)->toBe([$this->node->name.' pbs:backup/'.SNAPSHOT])
            ->and($state->nodes[$this->node->name]['pbs'])->toBe(['vm/100/2026-12-17T03:00:04Z'])
            ->and($this->backup->fresh())->toBeNull();
    });

    it('keeps the backup when Proxmox refuses, and says why to staff', function (): void {
        fakeArchives([$this->node->name => ['pbs' => [SNAPSHOT]]], deleteExit: PROTECTED_REFUSAL);

        $this->actingAs($this->user)->deleteJson($this->url)
            ->assertConflict()
            ->assertJsonPath('code', 'backup_deletion_refused')
            ->assertJsonPath('message', "The backup wasn't deleted because the node reported an error.");
        $this->actingAs(admin())->deleteJson($this->url)
            ->assertConflict()
            ->assertJsonPath('code', 'backup_deletion_refused')
            ->assertJsonPath('message', "Proxmox didn't delete the backup: ".PROTECTED_REFUSAL);

        expect($this->backup->fresh())->not->toBeNull()
            ->and(AuditLog::query()->where('event', AuditEvent::SERVER_BACKUP_DELETED)->exists())->toBeFalse();
    });

    it('leaves a slow one to the queue', function (): void {
        fakeArchives([$this->node->name => ['pbs' => [SNAPSHOT]]], 'busy', overrides: [
            '*/tasks/*/status' => Http::response(taskStatusFixture(['status' => 'running', 'exitstatus' => null])),
        ]);

        $this->actingAs($this->user)->deleteJson($this->url)->assertNoContent();

        expect($this->backup->fresh())->not->toBeNull();
        Queue::assertPushed(WaitUntilBackupIsDeletedJob::class, fn ($job) => $job->backup->is($this->backup)
            && $job->upid === 'UPID:delete' && $job->nodeId === $this->node->id);
    });

    it('drops the record of one on a storage that no longer exists', function (): void {
        $state = fakeArchives([$this->node->name => ['pbs' => "storage 'pbs' does not exist"]]);

        $this->actingAs($this->user)->deleteJson($this->url)->assertNoContent();

        expect($state->deleted)->toBe([])->and($this->backup->fresh())->toBeNull();
    });

    it('drops the record of one that an ordinary storage no longer lists', function (): void {
        $this->storage->update(['pve_type' => 'dir']);
        $this->backup->update(['file_name' => 'vzdump-qemu-100-2026_12_17-03_00_05.vma.zst']);
        $state = fakeArchives([$this->node->name => ['pbs' => ['vzdump-qemu-100-2026_12_16-03_00_05.vma.zst']]]);

        $this->actingAs($this->user)->deleteJson($this->url)->assertNoContent();

        expect($state->deleted)->toBe([])->and($this->backup->fresh())->toBeNull();
    });

    it('takes it as deleted when it went first', function (): void {
        // The list still had it, and somebody pruned it a moment later.
        fakeArchives([$this->node->name => ['pbs' => [SNAPSHOT]]], deleteExit: GONE_REFUSAL);

        $this->actingAs($this->user)->deleteJson($this->url)->assertNoContent();

        expect($this->backup->fresh())->toBeNull();
    });

    it('asks for it by name when the backup server does not list it', function (array $listed, string $exit, bool $isGone): void {
        $this->backup->update(['missing_since' => now()]);
        $state = fakeArchives([$this->node->name => ['pbs' => $listed]], deleteExit: $exit);

        $response = $this->actingAs(admin())->deleteJson($this->url);

        $isGone
            ? $response->assertNoContent()
            : $response->assertConflict()
                ->assertJsonPath('code', 'backup_deletion_refused')
                ->assertJsonPath('message', "Proxmox didn't delete the backup: {$exit}");
        expect($state->deleted)->toBe([$this->node->name.' pbs:backup/'.SNAPSHOT])
            ->and($this->backup->fresh() === null)->toBe($isGone);
    })->with([
        'nothing listed' => [[]],
        // After a change of the storage's user, the list has only what the new one made.
        'only the backups of another user' => [['vm/100/2026-12-18T03:00:05Z', 'vm/200/2026-12-17T03:00:05Z']],
    ])->with([
        'gone' => [GONE_REFUSAL, true],
        'gone with all others of the guest' => [GROUP_GONE_REFUSAL, true],
        'refused' => ['proxmox-backup-client failed: Error: backup owner check failed (west@pbs != east@pbs)', false],
        'not allowed to delete' => ['proxmox-backup-client failed: Error: permission check failed - missing Datastore.Modify|Datastore.Prune on /datastore/one/one', false],
    ]);

    it('refuses while the storage cannot be read, and names it only to staff', function (): void {
        fakeArchives([$this->node->name => ['pbs' => "error listing snapshots - 500 Can't connect to 192.0.2.4:8007"]]);

        $this->actingAs($this->user)->deleteJson($this->url)
            ->assertConflict()
            ->assertJsonPath('code', 'backup_storage_unavailable')
            ->assertJsonPath('message', "Convoy can't read the storage this backup is on. Try again later.");
        $this->actingAs(admin())->deleteJson($this->url)
            ->assertConflict()
            ->assertJsonPath('message', "Convoy can't read the storage this backup is on (pbs). Try again when its node and the storage are online.");

        expect($this->backup->fresh())->not->toBeNull();
    });

    it('deletes a file the server left on the node it moved from', function (): void {
        $old = Node::factory()->create(['name' => 'old']);
        $this->storage->update(['name' => 'local', 'pve_type' => 'dir', 'is_pve_shared' => false]);
        $old->storages()->attach($this->storage);
        $state = fakeArchives([$this->node->name => ['local' => []], 'old' => ['local' => [SNAPSHOT]]]);

        $this->actingAs($this->user)->deleteJson($this->url)->assertNoContent();

        expect($state->deleted)->toBe(['old local:backup/'.SNAPSHOT])->and($this->backup->fresh())->toBeNull();
    });
});

describe('deleting one that still runs', function (): void {
    beforeEach(fn () => $this->backup->update(['file_name' => null, 'completed_at' => null]));

    it('is refused, for the customer and for an administrator', function (): void {
        $state = fakeArchives([$this->node->name => ['pbs' => []]]);

        $this->actingAs($this->user)->deleteJson($this->url)
            ->assertConflict()
            ->assertJsonPath('code', 'backup_in_progress');
        $this->actingAs(User::factory()->create(['is_root_admin' => true]))
            ->deleteJson("/api/admin/backups/{$this->backup->uuid}")
            ->assertConflict();

        expect($this->backup->fresh())->not->toBeNull()->and($state->deleted)->toBe([]);
    });

    it('stops it when the whole server goes', function (): void {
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

    it('leaves out one that failed, unless it may have an archive', function (array $attributes, bool $isPurged): void {
        $this->backup->update(['file_name' => null, 'completed_at' => now(), ...$attributes]);

        [$purge, $batch] = (new BatchPurgeServerBackupsJob($this->server))->withFakeBatch();
        $purge->handle();

        expect($batch->added)->toHaveCount($isPurged ? 1 : 0);
    })->with([
        'failed' => [['error_code' => 'other', 'task_upid' => 'UPID:backup'], false],
        'never started' => [['error_code' => 'timeout'], false],
        'nobody saw it end' => [['error_code' => 'timeout', 'task_upid' => 'UPID:backup'], true],
    ]);

    it('deletes the archive when it finished before it could be stopped', function (): void {
        fakeArchives([$this->node->name => ['pbs' => [SNAPSHOT]]], overrides: ['*/tasks?*' => Http::response(['data' => []])]);
        $this->backup->update(['file_name' => SNAPSHOT, 'completed_at' => now()]);

        [$stop, $batch] = (new StopRunningBackupJob($this->backup))->withFakeBatch();
        app()->call([$stop, 'handle']);

        expect($batch->added[0])->toBeInstanceOf(DeleteBackupJob::class);
    });
});

describe('locking', function (): void {
    it('protects the archive in Proxmox, and unlocking takes that back', function (): void {
        $state = fakeArchives([$this->node->name => ['pbs' => [SNAPSHOT]]]);

        $this->actingAs($this->user)->patchJson($this->url, ['is_locked' => true])->assertOk();
        expect($state->protected)->toBe(['pbs:backup/'.SNAPSHOT])->and($this->backup->fresh()->is_locked)->toBeTrue();

        $this->patchJson($this->url, ['is_locked' => false])->assertOk();
        expect($state->protected)->toBe([])->and($this->backup->fresh()->is_locked)->toBeFalse();

        $this->deleteJson($this->url)->assertNoContent();
        expect($this->backup->fresh())->toBeNull();
    });

    it('does not say locked when Proxmox refused', function (): void {
        fakeArchives([$this->node->name => ['pbs' => [SNAPSHOT]]], overrides: [
            '*/storage/*/content/*' => Http::response(['data' => null, 'message' => 'permission check failed'], 500),
        ]);

        $this->actingAs($this->user)->patchJson($this->url, ['is_locked' => true])
            ->assertConflict()
            ->assertJsonPath('code', 'backup_protection_refused')
            ->assertJsonPath('message', "The backup's lock wasn't changed because the node reported an error.");
        $this->actingAs(admin())->patchJson($this->url, ['is_locked' => true])
            ->assertConflict()
            ->assertJsonPath('message', fn (string $message) => str_contains($message, 'permission check failed'));

        expect($this->backup->fresh()->is_locked)->toBeFalse();
    });

    it('still locks in Convoy on a storage that has no protection', function (): void {
        fakeArchives([$this->node->name => ['pbs' => [SNAPSHOT]]], overrides: [
            '*/storage/*/content/*' => Http::response(['data' => null, 'message' => "attribute 'protected' is not supported for storage type 'vault'"], 500),
        ]);

        $this->actingAs($this->user)->patchJson($this->url, ['is_locked' => true])->assertOk();

        expect($this->backup->fresh()->is_locked)->toBeTrue();
    });
});

describe('deleting with the server', function (): void {
    it('takes locked backups along', function (): void {
        $this->backup->update(['is_locked' => true]);
        $state = fakeArchives([$this->node->name => ['pbs' => [SNAPSHOT]]]);
        $state->protected = ['pbs:backup/'.SNAPSHOT];

        [$job, $batch] = (new DeleteBackupJob($this->backup))->withFakeBatch();
        app()->call([$job, 'handle']);
        app()->call([$batch->added[0], 'handle']);

        expect($this->backup->fresh())->toBeNull()->and($state->nodes[$this->node->name]['pbs'])->toBe([]);
    });

    it('fails with the reason when Proxmox refuses', function (): void {
        fakeArchives([$this->node->name => ['pbs' => [SNAPSHOT]]], deleteExit: PROTECTED_REFUSAL);

        [$job, $batch] = (new DeleteBackupJob($this->backup))->withFakeBatch();
        app()->call([$job, 'handle']);
        $wait = $batch->added[0];
        $wait->withFakeQueueInteractions();
        app()->call([$wait, 'handle']);

        $wait->assertFailedWith(BackupDeletionRefusedException::class);
        expect($this->backup->fresh())->not->toBeNull();
    });

    it('drops the record once the archive is gone', function (): void {
        fakeArchives([$this->node->name => ['pbs' => [SNAPSHOT]]]);

        [$job, $batch] = (new DeleteBackupJob($this->backup))->withFakeBatch();
        app()->call([$job, 'handle']);
        app()->call([$batch->added[0], 'handle']);

        expect($this->backup->fresh())->toBeNull();
    });

    it('keeps the record of one the backup server does not list and refuses to delete', function (): void {
        fakeArchives([$this->node->name => ['pbs' => ['vm/200/2026-12-17T03:00:05Z']]], deleteExit: 'proxmox-backup-client failed: Error: backup owner check failed (west@pbs != east@pbs)');

        [$job, $batch] = (new DeleteBackupJob($this->backup))->withFakeBatch();
        app()->call([$job, 'handle']);
        $wait = $batch->added[0]->withFakeQueueInteractions();
        app()->call([$wait, 'handle']);

        $wait->assertFailedWith(BackupDeletionRefusedException::class);
        expect($this->backup->fresh())->not->toBeNull();
    });

    it('passes over a backup whose storage no longer exists', function (): void {
        $state = fakeArchives([$this->node->name => []]);

        [$job, $batch] = (new DeleteBackupJob($this->backup))->withFakeBatch();
        app()->call([$job, 'handle']);

        expect($this->backup->fresh())->toBeNull()
            ->and($batch->added)->toBe([])
            ->and($state->deleted)->toBe([]);
    });
});

describe('waiting for a deletion on a backup server that does not list the backup', function (): void {
    it('goes by the task', function (array $listed, array $task, string $outcome): void {
        fakeArchives([$this->node->name => ['pbs' => $listed]], overrides: [
            '*/tasks/*/status' => Http::response(taskStatusFixture(['type' => 'imgdel', ...$task])),
        ]);
        $job = (new WaitUntilBackupIsDeletedJob($this->backup, 'UPID:delete', $this->node->id))->withFakeQueueInteractions();

        app()->call([$job, 'handle']);

        match ($outcome) {
            'released' => $job->assertReleased(3),
            'failed' => $job->assertFailedWith(BackupDeletionRefusedException::class),
            default => $job->assertNotReleased()->assertNotFailed(),
        };
        expect($this->backup->fresh() === null)->toBe($outcome === 'deleted');
    })->with([
        'nothing listed' => [[]],
        'other backups listed' => [['vm/100/2026-12-18T03:00:05Z']],
    ])->with([
        'still running' => [['status' => 'running', 'exitstatus' => null], 'released'],
        'deleted' => [['exitstatus' => 'OK'], 'deleted'],
        'gone before' => [['exitstatus' => GONE_REFUSAL], 'deleted'],
        'refused' => [['exitstatus' => PROTECTED_REFUSAL], 'failed'],
    ]);
});

describe('restoring', function (): void {
    it('does not call it gone when the backup server lists nothing', function (): void {
        fakeArchives([$this->node->name => ['pbs' => []]]);

        $this->actingAs(admin())->postJson("{$this->url}/restore")
            ->assertConflict()
            ->assertJsonPath('code', 'backup_storage_unavailable')
            ->assertJsonPath('message', fn (string $message) => str_starts_with($message, 'Proxmox lists no backups on pbs.'));
    });

    it('names the snapshot by its whole path', function (): void {
        $state = fakeArchives([$this->node->name => ['pbs' => [SNAPSHOT, 'vm/100/2026-12-17T03:00:04Z']]]);

        $this->actingAs($this->user)->postJson("{$this->url}/restore")->assertNoContent();

        expect($state->extracted)->toBe(['pbs:backup/'.SNAPSHOT]);
        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && str_ends_with($request->url(), '/qemu')
            && $request['archive'] === 'pbs:backup/'.SNAPSHOT);
        Queue::assertPushed(MonitorBackupRestorationJob::class);
    });

    it('finds it on the other name a new node has for the same backup server', function (): void {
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

    it('says when it is on the node the server moved from, and when it is gone', function (bool $isThere, string $code): void {
        $new = Node::factory()->create(['name' => 'new']);
        $this->server->update(['node_id' => $new->id]);
        fakeArchives([$this->node->name => ['pbs' => $isThere ? [SNAPSHOT] : ['vm/200/2026-12-17T03:00:05Z']]]);

        $this->actingAs($this->user)->postJson("{$this->url}/restore")
            ->assertConflict()
            ->assertJsonPath('code', $code);

        Queue::assertNotPushed(MonitorBackupRestorationJob::class);
    })->with([
        'elsewhere' => [true, 'backup_elsewhere'],
        'gone' => [false, 'backup_missing'],
    ]);

    it('says when the node does not have the key of an encrypted one, before the server is shut down', function (): void {
        fakeArchives([], overrides: [
            '*/status/current' => Http::response(file_get_contents(base_path('tests/Fixtures/Repositories/Server/GetRunningServerStatusData.json'))),
            '*/content?content=backup*' => Http::response(['data' => [[
                'volid' => 'pbs:backup/'.SNAPSHOT, 'format' => 'pbs-vm', 'size' => 32 * 1024 ** 3, 'ctime' => 1, 'vmid' => 100,
                'encrypted' => 'e3:34:f9:28:d2:b0:5f:bb',
            ]]]),
            '*/vzdump/extractconfig*' => Http::response(['data' => null, 'message' => 'proxmox-backup-client failed: Error: missing key - manifest was created with key e3:34:f9:28:d2:b0:5f:bb'], 500),
        ]);

        $this->actingAs($this->user)->postJson("{$this->url}/restore")
            ->assertConflict()
            ->assertJsonPath('code', 'backup_key_missing');
    });
});

describe('a backup from before archive names were read on a backup server', function (): void {
    beforeEach(fn () => $this->backup->update(['file_name' => null, 'size' => 0]));

    it('is found by its guest and time', function (): void {
        $state = fakeArchives([$this->node->name => ['pbs' => [SNAPSHOT, 'vm/100/2026-12-16T03:00:05Z']]], config: 'smbios1: uuid='.GUEST_UUID.",manufacturer=x\n");

        $this->actingAs($this->user)->deleteJson($this->url)->assertNoContent();

        expect($state->deleted)->toBe([$this->node->name.' pbs:backup/'.SNAPSHOT])
            ->and($this->backup->fresh())->toBeNull();
    });

    it('is not guessed at', function (array $archives, string $uuid): void {
        $state = fakeArchives([$this->node->name => ['pbs' => $archives]], config: "smbios1: uuid={$uuid}\n");

        $this->actingAs($this->user)->postJson("{$this->url}/restore")->assertConflict()->assertJsonPath('code', 'backup_missing');

        expect($state->deleted)->toBe([])->and($this->backup->fresh()->file_name)->toBeNull();
    })->with([
        'two in the same minutes' => [[SNAPSHOT, 'vm/100/2026-12-17T03:01:05Z'], GUEST_UUID],
        'VM 100 of another node' => [[SNAPSHOT], '99999999-4b5e-48b5-bc59-83a7ce139fbd'],
        'none from that time' => [['vm/100/2026-12-16T03:00:05Z'], GUEST_UUID],
    ]);

    it('does not take the archive of another backup', function (): void {
        Backup::factory()->for($this->server)->create(['storage_id' => $this->storage->id, 'file_name' => SNAPSHOT]);
        $state = fakeArchives([$this->node->name => ['pbs' => [SNAPSHOT]]], config: 'smbios1: uuid='.GUEST_UUID."\n");

        $this->actingAs($this->user)->deleteJson($this->url)->assertNoContent();

        expect($state->deleted)->toBe([]);
    });
});
