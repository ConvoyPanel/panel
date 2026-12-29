<?php

use App\Enums\Server\Backup\BackupErrorCode;
use App\Exceptions\Proxmox\RequestException;
use App\Jobs\Server\MonitorBackupJob;
use App\Models\Backup;
use Illuminate\Bus\UniqueLock;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;

const FILE_ARCHIVE = 'vzdump-qemu-100-2026_12_17-03_00_00.vma.zst';

const PBS_ARCHIVE = 'vm/100/2026-12-17T03:00:05Z';

/**
 * @param  list<string>  $lines
 * @param  list<array<string, mixed>>  $archives  what the storage lists
 */
function fakeBackupTask(string $status, array $lines, string $exitStatus = 'OK', array $archives = [], array $overrides = []): void
{
    fakeProxmox($overrides + [
        '*/tasks/*/status' => Http::response(taskStatusFixture([
            'type' => 'vzdump',
            'status' => $status,
            'exitstatus' => $status === 'running' ? null : $exitStatus,
        ]), 200),
        // Pages the way PVE does, so a short `limit` loses the tail.
        '*/tasks/*/log*' => function (Request $request) use ($lines) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return Http::response(['data' => collect($lines)
                ->map(fn (string $line, int $i) => ['n' => $i + 1, 't' => $line])
                ->slice((int) ($query['start'] ?? 0), (int) ($query['limit'] ?? 50))
                ->values()
                ->all(),
            ], 200);
        },
        '*/content?*' => Http::response(['data' => $archives], 200),
    ]);
}

/** One entry of a storage's content, named after the test's storage. */
function archive(string $filename, array $extra = []): array
{
    return [
        'volid' => test()->backup->storage->name.":backup/{$filename}",
        'format' => str_contains($filename, '/') ? 'pbs-vm' : 'vma.zst',
        'content' => 'backup',
        'size' => 32 * 1024 ** 3,
        'ctime' => now()->timestamp,
        'vmid' => 100,
        ...$extra,
    ];
}

beforeEach(function (): void {
    Sleep::fake();
    [, , $server] = createServerModel();
    $this->backup = Backup::factory()->for($server)->create([
        'storage_id' => $server->storage_id,
        'file_name' => null,
        'size' => 0,
        'is_locked' => false,
        'completed_at' => null,
    ]);
});

function monitor(Backup $backup): void
{
    app()->call([new MonitorBackupJob($backup, 'dummy-upid'), 'handle']);
}

afterEach(fn () => Sleep::fake(false));

it('records the last percent vzdump reported while the backup runs', function (): void {
    fakeBackupTask('running', [
        "INFO: creating vzdump archive '/mnt/dump/vzdump-qemu-100-2026_12_17-03_00_00.vma.zst'",
        'INFO: started backup task',
        'INFO:   0% (0.0 B of 32.0 GiB) in 0s, read: 0 B/s, write: 0 B/s',
        'INFO:   7% (2.3 GiB of 32.0 GiB) in 3s, read: 780.1 MiB/s, write: 210.4 MiB/s',
        'INFO:  42% (13.4 GiB of 32.0 GiB) in 18s, read: 750.0 MiB/s, write: 205.0 MiB/s',
    ]);

    monitor($this->backup);

    expect($this->backup->fresh())
        ->progress->toBe(42)
        ->completed_at->toBeNull();
});

it('leaves progress empty until vzdump writes a progress line', function (): void {
    fakeBackupTask('running', ['INFO: starting new backup job: vzdump 100']);

    monitor($this->backup);

    expect($this->backup->fresh()->progress)->toBeNull();
});

it('tells that another node uses the namespace, from what a backup server says', function (string $error): void {
    fakeBackupTask('stopped', [
        "INFO: creating Proxmox Backup Server archive 'vm/100/2026-12-24T05:06:01Z'",
        "ERROR: VM 100 qmp command 'backup' failed - backup connect failed: command error: {$error}",
        'INFO: aborting backup job',
        "ERROR: Backup of VM 100 failed - VM 100 qmp command 'backup' failed - backup connect failed: command error: {$error}",
    ], exitStatus: 'job errors');

    app()->call([(new MonitorBackupJob($this->backup, 'UPID:node:1'))->withFakeQueueInteractions(), 'handle']);

    expect($this->backup->fresh())
        ->error_code->toBe(BackupErrorCode::NAMESPACE_SHARED)
        ->completed_at->not->toBeNull()
        ->and(mb_strlen($this->backup->fresh()->error_message))->toBeLessThanOrEqual(255);
})->with([
    'both at once, on a datastore with a long path' => ['unable to acquire backup group lock "/run/proxmox-backup/locks/a-datastore-with-a-long-name/shared/vm-100" while creating locked backup group "/mnt/datastore/a-datastore-with-a-long-name/ns/shared/vm/100"'],
    'different users' => ['backup owner check failed (west@pbs != east@pbs)'],
]);

it('says that the storage couldn\'t be reached, and which one, to an administrator', function (array $lines, string $exitStatus): void {
    fakeBackupTask('stopped', $lines, $exitStatus);

    app()->call([(new MonitorBackupJob($this->backup, 'UPID:node:1'))->withFakeQueueInteractions(), 'handle']);

    $server = $this->backup->server;
    expect($this->backup->fresh())
        ->error_code->toBe(BackupErrorCode::STORAGE_UNREACHABLE)
        ->error_message->toStartWith("Couldn't reach {$this->backup->storage->name} from {$server->node->display_name}: ");

    $this->actingAs($server->user)->getJson("/api/client/v1/servers/{$server->uuid}/backups")
        ->assertJsonPath('data.0.error_code', 'storage_unreachable')
        ->assertJsonPath('data.0.error_message', null);
})->with([
    'a backup server that\'s down' => [
        ['INFO: starting new backup job: vzdump 100 --storage pbs-test'],
        "could not activate storage 'pbs-test': pbs-test: error fetching datastores - 500 Can't connect to 10.0.0.9:8007 (Connection timed out)",
    ],
    'one that went down before the upload' => [
        ['ERROR: VM 100 qmp command \'backup\' failed - backup connect failed: error trying to connect: tcp connect error: deadline has elapsed'],
        'job errors',
    ],
    'a network share that\'s down' => [[], "could not activate storage 'share': storage 'share' is not online"],
]);

it('finds the error line past the first hundred lines of a long log', function (): void {
    $lines = ["INFO: creating vzdump archive '/mnt/dump/vzdump-qemu-100-2026_12_17-03_00_00.vma.zst'"];
    foreach (range(0, 150) as $i) {
        $lines[] = sprintf('INFO: %3d%% (1.0 GiB of 32.0 GiB) in %ds', min($i, 99), $i);
    }
    $lines[] = 'ERROR: job failed with err -28 - No space left on device';
    fakeBackupTask('stopped', $lines, 'job errors');

    monitor($this->backup);

    expect($this->backup->fresh())
        ->error_message->toBe('job failed with err -28 - No space left on device')
        ->completed_at->not->toBeNull();
});

it('follows a backup again once its job is gone, and only then', function (): void {
    $this->backup->forceFill(['task_upid' => 'dummy-upid', 'created_at' => now()->subMinutes(10)])->save();

    // It still has its job, which holds the lock.
    MonitorBackupJob::dispatch($this->backup, 'dummy-upid');
    $this->artisan('maintenance:resume-lost-backups');
    Queue::assertPushedTimes(MonitorBackupJob::class, 1);

    // Redis lost its data, and the lock with it.
    $loseLock = fn () => (new UniqueLock(Cache::store()))->release(new MonitorBackupJob($this->backup, 'dummy-upid'));
    $loseLock();
    $this->artisan('maintenance:resume-lost-backups');
    Queue::assertPushedTimes(MonitorBackupJob::class, 2);

    $this->backup->update(['completed_at' => now()]);
    $loseLock();
    $this->artisan('maintenance:resume-lost-backups');
    Queue::assertPushedTimes(MonitorBackupJob::class, 2);
});

describe('one that takes very long', function (): void {
    beforeEach(function (): void {
        $this->backup->forceFill(['task_upid' => 'dummy-upid', 'created_at' => now()->subHours(7)])->save();
        $this->prune = fn () => $this->artisan('maintenance:prune-backups', ['--prune-age' => 360])->assertSuccessful();
    });

    it('is left alone while Proxmox is still at it', function (): void {
        $this->backup->forceFill(['created_at' => now()->subHours(40)])->save();
        fakeBackupTask('running', []);

        ($this->prune)();

        expect($this->backup->fresh()->completed_at)->toBeNull();
    });

    it('is marked as failed when Proxmox knows nothing of it', function (?string $upid): void {
        $this->backup->update(['task_upid' => $upid]);
        fakeProxmox(['*/tasks/*/status' => Http::response(['data' => null, 'message' => 'unable to parse worker upid'], 400)]);

        ($this->prune)();

        expect($this->backup->fresh())
            ->error_code->toBe(BackupErrorCode::TIMEOUT)
            ->completed_at->not->toBeNull();
    })->with(['a task that is gone' => 'dummy-upid', 'no task' => null]);

    it('gets a day when the node does not answer', function (int $hours, bool $isFailed): void {
        $this->backup->forceFill(['created_at' => now()->subHours($hours)])->save();
        // The second one on the node isn't asked about.
        Backup::factory()->for($this->backup->server)->create(['storage_id' => $this->backup->storage_id, 'completed_at' => null])
            ->forceFill(['task_upid' => 'dummy-upid', 'created_at' => $this->backup->created_at])->save();
        $asked = 0;
        Http::fake(function () use (&$asked): void {
            $asked++;

            throw new ConnectionException('Connection refused');
        });

        ($this->prune)();

        expect(Backup::query()->failed()->count())->toBe($isFailed ? 2 : 0)->and($asked)->toBe(1);
    })->with(['seven hours' => [7, false], 'more than a day' => [25, true]]);

    it('can be used once it has succeeded, though it was marked as failed', function (): void {
        $this->backup->update(['error_code' => BackupErrorCode::TIMEOUT, 'error_message' => 'Backup did not complete in time.', 'completed_at' => now()]);
        fakeBackupTask('stopped', ["INFO: creating vzdump archive '/mnt/dump/".FILE_ARCHIVE."'"], archives: [archive(FILE_ARCHIVE)]);

        monitor($this->backup);

        expect($this->backup->fresh())
            ->error_code->toBeNull()
            ->error_message->toBeNull()
            ->file_name->toBe(FILE_ARCHIVE)
            ->and(Backup::query()->successful()->count())->toBe(1);
    });

    it('is put right when that happened on an older version', function (): void {
        $late = ['error_code' => BackupErrorCode::TIMEOUT, 'error_message' => 'Backup did not complete in time and was marked as failed.', 'completed_at' => now()];
        $this->backup->update([...$late, 'file_name' => FILE_ARCHIVE, 'size' => 1234]);
        $lost = Backup::factory()->for($this->backup->server)->create([...$late, 'storage_id' => $this->backup->storage_id, 'file_name' => null, 'size' => 0]);

        (require database_path('migrations/2026_12_24_300010_put_late_backups_right.php'))->up();

        expect($this->backup->fresh()->error_code)->toBeNull()
            ->and($this->backup->fresh()->error_message)->toBeNull()
            ->and($lost->fresh()->error_code)->toBe(BackupErrorCode::TIMEOUT);
    });
});

describe('the archive', function (): void {
    it('is named after the file on an ordinary storage', function (): void {
        fakeBackupTask('stopped', ["INFO: creating vzdump archive '/mnt/dump/".FILE_ARCHIVE."'"], archives: [
            archive('vzdump-qemu-100-2026_12_16-03_00_00.vma.zst', ['size' => 5]),
            archive(FILE_ARCHIVE, ['size' => 1234]),
        ]);

        monitor($this->backup);

        expect($this->backup->fresh())
            ->file_name->toBe(FILE_ARCHIVE)
            ->size->toBe(1234)
            ->error_code->toBeNull()
            ->completed_at->not->toBeNull();
    });

    it('keeps the whole path on a backup server, and takes the size from the storage', function (string $line): void {
        fakeBackupTask('stopped', [$line, 'INFO: 100% (32.0 GiB of 32.0 GiB) in 40s'], archives: [
            // Another node's VM 100, on the same datastore.
            archive('vm/100/2026-12-17T03:00:04Z', ['size' => 5]),
            archive(PBS_ARCHIVE),
        ]);

        monitor($this->backup);

        expect($this->backup->fresh())
            ->file_name->toBe(PBS_ARCHIVE)
            ->size->toBe(32 * 1024 ** 3)
            ->error_code->toBeNull();
    })->with([
        'a Proxmox Backup Server' => "INFO: creating Proxmox Backup Server archive '".PBS_ARCHIVE."'",
        'a storage plugin' => "INFO: creating Example Vault archive '".PBS_ARCHIVE."'",
    ]);

    it('records what a backup added to a backup server', function (): void {
        fakeBackupTask('stopped', [
            "INFO: creating Proxmox Backup Server archive '".PBS_ARCHIVE."'",
            'INFO: backup was done incrementally, reused 31.90 GiB (99%)',
            'INFO: transferred 96.00 MiB in 2 seconds (48.0 MiB/s)',
        ], archives: [archive(PBS_ARCHIVE)]);

        monitor($this->backup);

        expect($this->backup->fresh())
            ->size->toBe(32 * 1024 ** 3)
            ->added_size->toBe((int) ceil(96.005 * 1024 ** 2))
            ->and($this->backup->server->nonFailedBackupSize())->toBe((int) ceil(96.005 * 1024 ** 2));
    });

    it('counts the full size when the log does not say what was added, or it is a file', function (string $name): void {
        fakeBackupTask('stopped', [
            str_contains($name, '/')
                ? "INFO: creating Proxmox Backup Server archive '{$name}'"
                : "INFO: creating vzdump archive '/mnt/dump/{$name}'",
            ...(str_contains($name, '/') ? [] : ['INFO: backup is sparse: 30.00 GiB (93%) total zero data', 'INFO: transferred 32.00 GiB in 40 seconds (819.2 MiB/s)']),
        ], archives: [archive($name)]);

        monitor($this->backup);

        expect($this->backup->fresh()->added_size)->toBeNull()
            ->and($this->backup->server->nonFailedBackupSize())->toBe(32 * 1024 ** 3);
    })->with([PBS_ARCHIVE, FILE_ARCHIVE]);

    it('counts a backup that ended with warnings', function (): void {
        fakeBackupTask('stopped', ["INFO: creating Proxmox Backup Server archive '".PBS_ARCHIVE."'"], 'WARNINGS: 1', [archive(PBS_ARCHIVE)]);

        monitor($this->backup);

        expect($this->backup->fresh())->file_name->toBe(PBS_ARCHIVE)->error_code->toBeNull();
    });

    it('fails a backup whose archive is not on the storage', function (array $archives): void {
        fakeBackupTask('stopped', ["INFO: creating Proxmox Backup Server archive '".PBS_ARCHIVE."'"], archives: array_map(
            fn (array $archive) => archive(...$archive),
            $archives,
        ));

        monitor($this->backup);

        expect($this->backup->fresh())
            ->error_code->toBe(BackupErrorCode::ARCHIVE_MISSING)
            ->file_name->toBeNull()
            ->completed_at->not->toBeNull();
    })->with([
        'nothing there' => [[]],
        // What a backup server lists for a snapshot that broke off.
        'an unfinished snapshot' => [[[PBS_ARCHIVE, ['size' => 1]]]],
        'another guest with the same VMID' => [[['vm/100/2026-12-17T03:00:04Z']]],
    ]);

    it('waits for the storage to answer before it calls the backup finished', function (): void {
        fakeBackupTask('stopped', ["INFO: creating Proxmox Backup Server archive '".PBS_ARCHIVE."'"], overrides: [
            '*/content?*' => Http::response(['message' => "error listing snapshots - 500 Can't connect"], 500),
        ]);

        expect(fn () => monitor($this->backup))->toThrow(RequestException::class)
            ->and($this->backup->fresh()->completed_at)->toBeNull();
    });

    it('keeps a good archive when the task fails after writing it', function (): void {
        fakeBackupTask('stopped', [
            "INFO: creating vzdump archive '/mnt/dump/".FILE_ARCHIVE."'",
            'INFO: archive file size: 1.20GB',
            'ERROR: prune: permission denied',
        ], 'job errors', [archive(FILE_ARCHIVE, ['size' => 1234])]);

        monitor($this->backup);

        expect($this->backup->fresh())->file_name->toBe(FILE_ARCHIVE)->size->toBe(1234)->error_code->toBeNull();
    });

    it('goes by the time and the guest when the log does not name it', function (): void {
        $this->backup->server->update(['vmid' => 100, 'smbios_uuid' => '11fe2c20-4b5e-48b5-bc59-83a7ce139fbd']);
        fakeBackupTask('stopped', ['INFO: something new'], archives: [
            archive('vm/100/2026-12-10T03:00:05Z', ['ctime' => now()->subWeek()->timestamp]),
            archive(PBS_ARCHIVE),
        ], overrides: [
            '*/extractconfig*' => Http::response(['data' => "smbios1: uuid=11fe2c20-4b5e-48b5-bc59-83a7ce139fbd\n"]),
        ]);

        monitor($this->backup);

        expect($this->backup->fresh())->file_name->toBe(PBS_ARCHIVE)->error_code->toBeNull();
    });

    it('is protected in Proxmox when the backup is locked', function (): void {
        $this->backup->update(['is_locked' => true]);
        fakeBackupTask('stopped', ["INFO: creating Proxmox Backup Server archive '".PBS_ARCHIVE."'"], archives: [archive(PBS_ARCHIVE)]);

        monitor($this->backup);

        Http::assertSent(fn (Request $request) => $request->method() === 'PUT'
            && str_ends_with(rawurldecode($request->url()), ':backup/'.PBS_ARCHIVE)
            && $request['protected'] === 1);
        expect($this->backup->fresh()->error_code)->toBeNull();
    });
});
