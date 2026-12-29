<?php

use App\Enums\Audit\AuditEvent;
use App\Enums\Server\DeploymentStatus;
use App\Enums\Server\DeploymentType;
use App\Enums\Server\ProgressMode;
use App\Enums\Server\ServerLifecycle;
use App\Jobs\Server\MonitorBackupRestorationJob;
use App\Models\AuditLog;
use App\Models\Backup;
use App\Models\Deployment;
use App\Models\Server;
use App\Models\SystemActor;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/*
 * Restoring a backup: Proxmox VE 9.3 refuses a backup taken before a rebuild
 * unless it is told the identity mismatch is fine, and a restore that fails
 * has to be reported as one, since it can fail after the disks are replaced.
 */

/** The qmrestore log QA saw for a truncated archive, which had already replaced the disks. */
const TRUNCATED_RESTORE_LOG = [
    'restore vma archive: zstd -q -d -c -- /var/lib/vz/dump/vzdump-qemu-102-2026_12_18-10_15_25.vma.zst | vma extract -v -r /var/tmp/vzdumptmp52520.fifo - /var/tmp/vzdumptmp52520',
    "new volume ID is 'local:102/vm-102-disk-0.qcow2'",
    "map 'drive-scsi0' to '/var/lib/vz/images/102/vm-102-disk-0.qcow2' (write zeros = 0)",
    '/var/lib/vz/dump/vzdump-qemu-102-2026_12_18-10_15_25.vma.zst : Read error (39) : premature end',
    'vma: restore failed - short vma extent (2030592 < 3392000)',
    'error before or during data restore, some or all disks were not completely restored. VM 102 state is NOT cleaned up.',
    "TASK ERROR: command 'set -o pipefail && zstd -q -d -c -- /var/lib/vz/dump/vzdump-qemu-102-2026_12_18-10_15_25.vma.zst | vma extract -v -r /var/tmp/vzdumptmp52520.fifo - /var/tmp/vzdumptmp52520' failed: exit code 133",
];

const IDENTITY_MISMATCH = "backup belongs to another guest: its uid '5sxpizssat3rjtu6uc3p' differs from uid 'yv3qeg7n7j53ug27bknr' of the existing VM 103 - use 'allow-identity-mismatch' to overwrite the VM anyway";

/** A stopped server and a finished backup of it, restored through the client API. */
function restoreRequest(): array
{
    [$user, , $server] = createServerModel();
    $backup = Backup::factory()->for($server)->create([
        'storage_id' => $server->storage_id,
        'name' => 'locked-one',
        'file_name' => 'vzdump-qemu-102-2026_12_18-10_15_25.vma.zst',
        'is_locked' => false,
    ]);

    return [$user, $server, $backup];
}

function fakeRestoreNode(array $overrides = []): void
{
    Http::fake($overrides + [
        '*/status/current' => Http::response(
            file_get_contents(base_path('tests/Fixtures/Repositories/Server/GetStoppedServerStatusData.json')),
            200,
        ),
        '*/api2/json/nodes/*/qemu' => Http::response(['data' => 'UPID:node:restore'], 200),
        ...fakeRestorePreflight(),
        '*' => Http::response(['data' => 'dummy-upid'], 200),
    ]);
}

/** The restore task, ended with $exitStatus, and its log. */
function fakeRestoreTask(string $exitStatus, array $log = []): void
{
    fakeProxmox([
        '*/tasks/*/status' => Http::response(taskStatusFixture(['type' => 'qmrestore', 'exitstatus' => $exitStatus]), 200),
        '*/tasks/*/log*' => Http::response(['data' => collect($log)
            ->map(fn (string $line, int $i) => ['n' => $i + 1, 't' => $line])
            ->all(),
        ], 200),
    ]);
}

/** A restore deployment the way the restore request leaves it, with the job that watches it. */
function restoringServer(): array
{
    [, $server, $backup] = restoreRequest();
    $server->update(['lifecycle' => ServerLifecycle::RESTORING_BACKUP]);

    $deployment = Deployment::create([
        'server_id' => $server->id,
        'type' => DeploymentType::RESTORE,
        'status' => DeploymentStatus::RUNNING,
        'should_start_on_completion' => false,
        'requested_at' => now(),
        'started_at' => now(),
    ]);
    $deployment->steps()->create([
        'name' => 'restore-backup',
        'status' => DeploymentStatus::RUNNING,
        'task_upid' => 'UPID:node:restore',
    ]);

    return [$server, $deployment, new MonitorBackupRestorationJob($server, 'UPID:node:restore', $backup->id)];
}

describe('asking for a restore', function (): void {
    it('tells Proxmox to restore over a guest whose identity changed', function (): void {
        fakeRestoreNode();
        Queue::fake();
        [$user, $server, $backup] = restoreRequest();

        $this->actingAs($user)
            ->postJson("/api/client/v1/servers/{$server->uuid}/backups/{$backup->uuid}/restore")
            ->assertNoContent();

        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && str_ends_with($request->url(), '/qemu')
            && $request->data() === [
                'vmid' => $server->vmid,
                'force' => true,
                'archive' => "{$backup->storage->name}:backup/{$backup->file_name}",
                'allow-identity-mismatch' => true,
            ]);
    });

    it('restores without the override on a Proxmox VE that does not know it', function (): void {
        $restores = [];
        fakeRestoreNode(['*/api2/json/nodes/*/qemu' => function (Request $request) use (&$restores) {
            $restores[] = $request->data();

            return array_key_exists('allow-identity-mismatch', $request->data())
                ? Http::response(['errors' => ['allow-identity-mismatch' => 'property is not defined in schema and the schema does not allow additional properties'], 'data' => null], 400)
                : Http::response(['data' => 'UPID:node:restore'], 200);
        }]);
        Queue::fake();
        [$user, $server, $backup] = restoreRequest();

        $this->actingAs($user)
            ->postJson("/api/client/v1/servers/{$server->uuid}/backups/{$backup->uuid}/restore")
            ->assertNoContent();

        expect($restores)->toHaveCount(2)
            ->and($restores[1])->not->toHaveKey('allow-identity-mismatch');
    });

    it('tracks the restore as a deployment the progress screen can show', function (): void {
        fakeRestoreNode();
        Queue::fake();
        [$user, $server, $backup] = restoreRequest();

        $this->actingAs($user)
            ->postJson("/api/client/v1/servers/{$server->uuid}/backups/{$backup->uuid}/restore")
            ->assertNoContent();

        $deployment = $server->deployments()->sole();

        expect($server->fresh()->lifecycle)->toBe(ServerLifecycle::RESTORING_BACKUP)
            ->and($deployment->type)->toBe(DeploymentType::RESTORE)
            ->and($deployment->status)->toBe(DeploymentStatus::RUNNING)
            ->and($deployment->steps()->orderBy('sequence')->pluck('name')->all())->toBe(['restore-backup', 'apply-settings'])
            ->and($deployment->steps()->where('name', 'restore-backup')->sole())
            ->status->toBe(DeploymentStatus::RUNNING)
            ->task_upid->toBe('UPID:node:restore');

        Queue::assertPushed(MonitorBackupRestorationJob::class, fn ($job) => $job->upid === 'UPID:node:restore'
            && $job->backupId === $backup->id);

        // Recorded as asked for, which the activity feed words as started.
        expect(AuditLog::query()->where('event', AuditEvent::SERVER_BACKUP_RESTORED)->sole()->properties)
            ->toMatchArray(['backup' => 'locked-one']);
    });
});

describe('when the restore task ends', function (): void {
    it('finishes the restore when Proxmox did', function (): void {
        fakeRestoreTask('OK');
        [$server, $deployment, $job] = restoringServer();

        app()->call([$job, 'handle']);

        expect($server->fresh()->lifecycle)->toBe(ServerLifecycle::READY)
            ->and($deployment->fresh()->status)->toBe(DeploymentStatus::COMPLETED)
            ->and($deployment->steps()->sole()->status)->toBe(DeploymentStatus::COMPLETED)
            ->and(AuditLog::query()->where('event', AuditEvent::SERVER_BACKUP_RESTORE_FAILED)->exists())->toBeFalse();
    });

    it('fails the restore with the reason from the log, and says the disks may have changed', function (): void {
        fakeRestoreTask("command 'set -o pipefail && zstd -q -d -c -- /var/lib/vz/dump/vzdump-qemu-102-2026_12_18-10_15_25.vma.zst | vma extract' failed: exit code 133", TRUNCATED_RESTORE_LOG);
        [$server, $deployment, $job] = restoringServer();

        app()->call([$job, 'handle']);

        $step = $deployment->steps()->sole();

        // Ready, so it can be restored again or rebuilt, but not reported as restored.
        expect($server->fresh()->lifecycle)->toBe(ServerLifecycle::READY)
            ->and($deployment->fresh()->status)->toBe(DeploymentStatus::FAILED)
            ->and($step->status)->toBe(DeploymentStatus::FAILED)
            ->and($step->error_message)->toBe('Proxmox could not restore the backup: vma: restore failed - short vma extent (2030592 < 3392000)');

        $this->actingAs($server->user)
            ->getJson("/api/client/v1/servers/{$server->uuid}/deployment")
            ->assertOk()
            ->assertJsonPath('data.type', 'restore')
            ->assertJsonPath('data.status', 'failed')
            ->assertJsonPath('data.steps.0.error_reason', "The node reported an error. The server's disks may have been changed.")
            ->assertJsonPath('data.steps.0.error_message', null);

        $this->actingAs(admin())
            ->getJson("/api/admin/servers/{$server->uuid}/deployment")
            ->assertOk()
            ->assertJsonPath('data.steps.0.error_message', 'Proxmox could not restore the backup: vma: restore failed - short vma extent (2030592 < 3392000)');
    });

    it('records the failure in the server\'s activity', function (): void {
        fakeRestoreTask('command failed: exit code 133', TRUNCATED_RESTORE_LOG);
        [$server, , $job] = restoringServer();

        app()->call([$job, 'handle']);

        $entry = AuditLog::query()->where('event', AuditEvent::SERVER_BACKUP_RESTORE_FAILED)->sole();

        expect($entry->subject_id)->toBe($server->id)
            ->and($entry->actor_type)->toBe(SystemActor::class)
            ->and($entry->properties->all())->toBe([
                'backup' => 'locked-one',
                'backup_uuid' => Backup::query()->sole()->uuid,
                'error_code' => 'other',
            ]);
    });

    it('leaves out the warning about the disks when Proxmox refused before touching them', function (): void {
        fakeRestoreTask(IDENTITY_MISMATCH, ['TASK ERROR: '.IDENTITY_MISMATCH]);
        [$server, , $job] = restoringServer();

        app()->call([$job, 'handle']);

        $this->actingAs($server->user)
            ->getJson("/api/client/v1/servers/{$server->uuid}/deployment")
            ->assertJsonPath('data.steps.0.error_code', 'identity_mismatch')
            ->assertJsonPath('data.steps.0.error_reason', 'The backup was taken from a different virtual machine.');
    });

    it('still ends a restore queued before restores were deployments', function (): void {
        fakeRestoreTask('VM is locked (backup)');
        [, $server] = restoreRequest();
        $server->update(['lifecycle' => ServerLifecycle::RESTORING_BACKUP]);

        app()->call([new MonitorBackupRestorationJob($server, 'UPID:node:restore'), 'handle']);

        expect($server->fresh()->lifecycle)->toBe(ServerLifecycle::READY)
            ->and(AuditLog::query()->where('event', AuditEvent::SERVER_BACKUP_RESTORE_FAILED)->sole()->properties->all())
            ->toBe([]);
    });

    it('gives up on a restore that never reported back', function (): void {
        [$server, $deployment] = restoringServer();
        $deployment->update(['started_at' => now()->subDays(2)]);

        $this->artisan('maintenance:prune-deployments', ['--stuck-age' => 1440, '--retention-period' => 0])
            ->assertSuccessful();

        expect($server->fresh()->lifecycle)->toBe(ServerLifecycle::READY)
            ->and($deployment->fresh()->status)->toBe(DeploymentStatus::FAILED)
            ->and($deployment->steps()->sole())
            ->status->toBe(DeploymentStatus::FAILED)
            ->error_code->toBe('timeout');
    });

    it('reads how far the copy is', function (array $log, int $current, int $total): void {
        fakeProxmox([
            '*/tasks/*/status' => Http::response(taskStatusFixture(['status' => 'running', 'exitstatus' => null]), 200),
            '*/tasks/*/log*' => Http::response(['data' => collect($log)
                ->map(fn (string $line, int $i) => ['n' => $i + 1, 't' => $line])
                ->all()]),
        ]);
        [, $deployment, $job] = restoringServer();

        app()->call([$job, 'handle']);

        expect($deployment->steps()->sole())
            ->progress_mode->toBe(ProgressMode::DETERMINATE)
            ->progress_current->toBe($current)
            ->progress_total->toBe($total);
    })->with([
        'a file, with every disk in it' => [[
            "new volume ID is 'local-lvm:vm-100-disk-0'",
            "new volume ID is 'local-lvm:vm-100-disk-1'",
            'progress 1% (read 343670784 bytes, duration 0 sec)',
            'progress 42% (read 14431092736 bytes, duration 31 sec)',
        ], 42, 100],
        'the second of two disks on a backup server' => [[
            "new volume ID is 'local-lvm:vm-100-cloudinit'",
            "new volume ID is 'local-lvm:vm-100-disk-0'",
            "new volume ID is 'local-lvm:vm-100-disk-1'",
            'restore proxmox backup image: /usr/bin/pbs-restore vm/100/2026-12-24T03:00:05Z drive-scsi0.img.fidx',
            'progress 100% (read 8589934592 bytes, zeroes = 60% (5153960755 bytes), duration 12 sec)',
            'restore image complete (bytes=8589934592, duration=12.10s, speed=677.01MB/s)',
            'restore proxmox backup image: /usr/bin/pbs-restore vm/100/2026-12-24T03:00:05Z drive-scsi1.img.fidx',
            'progress 25% (read 2147483648 bytes, zeroes = 0% (0 bytes), duration 4 sec)',
        ], 125, 200],
    ]);

    it('waits while the task runs', function (): void {
        fakeProxmox(['*/tasks/*/status' => Http::response(taskStatusFixture(['status' => 'running', 'exitstatus' => null]), 200)]);
        [$server, $deployment, $job] = restoringServer();

        app()->call([$job, 'handle']);

        expect($server->fresh()->lifecycle)->toBe(ServerLifecycle::RESTORING_BACKUP)
            ->and($deployment->fresh()->status)->toBe(DeploymentStatus::RUNNING);
    });
});

describe('after a failed install', function (): void {
    beforeEach(function (): void {
        Queue::fake();
        [$this->user, $this->server, $this->backup] = restoreRequest();
        $this->server->update(['lifecycle' => ServerLifecycle::INSTALL_FAILED]);
        $this->restore = fn () => $this->actingAs($this->user)
            ->postJson("/api/client/v1/servers/{$this->server->uuid}/backups/{$this->backup->uuid}/restore");
    });

    /** The node has no VM with the server's VMID any more. */
    function fakeNodeWithoutGuest(): void
    {
        $gone = fn () => Http::response(['message' => "Configuration file 'nodes/pve/qemu-server/100.conf' does not exist\n"], 500);

        fakeRestoreNode(['*/config' => $gone, '*/status/current' => $gone, '*/firewall/*' => $gone]);
    }

    it('brings the server back from a backup', function (): void {
        fakeNodeWithoutGuest();

        $this->actingAs($this->user)->getJson("/api/client/v1/servers/{$this->server->uuid}/backups")->assertOk();
        ($this->restore)()->assertNoContent();

        Http::assertSent(fn (Request $request) => $request->method() === 'POST' && str_ends_with($request->url(), '/qemu'));
        expect($this->server->fresh()->lifecycle)->toBe(ServerLifecycle::RESTORING_BACKUP);
    });

    it('is a failed install again when the restore fails', function (): void {
        [$server, $deployment, $job] = restoringServer();
        $deployment->update(['context' => ['after_failed_install' => true]]);
        fakeRestoreTask('no space left on device');

        app()->call([$job, 'handle']);

        expect($server->fresh()->lifecycle)->toBe(ServerLifecycle::INSTALL_FAILED);
    });

    it('stays closed while the server is suspended', function (): void {
        $this->server->update(['suspended_at' => now()]);

        ($this->restore)()->assertConflict();
        $this->actingAs($this->user)->getJson("/api/client/v1/servers/{$this->server->uuid}/backups")->assertConflict();
    });
});
