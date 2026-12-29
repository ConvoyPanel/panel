<?php

use App\Enums\Audit\AuditEvent;
use App\Enums\Network\AddressState;
use App\Enums\Server\DeploymentStatus;
use App\Enums\Server\ServerFlagReason;
use App\Enums\Server\ServerLifecycle;
use App\Enums\Server\ServerPermission;
use App\Exceptions\Http\Server\GuestIdentityException;
use App\Exceptions\Http\Server\PowerActionRefusedException;
use App\Exceptions\Service\Backup\BackupArchiveMissingException;
use App\Exceptions\Service\Server\ServerStillRunningException;
use App\Jobs\Server\ApplyRestoredSettingsJob;
use App\Jobs\Server\CompleteDeploymentJob;
use App\Jobs\Server\FindRestoreTaskJob;
use App\Jobs\Server\MonitorBackupRestorationJob;
use App\Jobs\Server\SendPowerCommandJob;
use App\Jobs\Server\ShutDownForRestoreJob;
use App\Models\Address;
use App\Models\AuditLog;
use App\Models\Backup;
use App\Models\DeploymentStep;
use App\Models\NetworkInterface;
use App\Models\Server;
use App\Models\ServerDisk;
use App\Services\Proxmox\Server\ProxmoxPowerClient;
use App\Services\Servers\Power\ServerPowerLockService;
use App\Support\Backups\BackupContents;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Tests\Support\FakeGuest;

/*
 * What is left of a server after a restore. The backup decides the data; the panel decides the
 * plan, the network and the firewall. FakeGuest does what Proxmox VE 9.3 was seen to do.
 */

const RESTORE_GIB = 1024 ** 3;

beforeEach(function (): void {
    Sleep::fake();
    Queue::fake();

    [$this->user, $this->node, $this->server] = createServerModel();
    $this->server->storage->update(['name' => 'local-lvm', 'overallocate' => null]);

    $bridge = NetworkInterface::factory()->create(['node_id' => $this->node->id, 'name' => 'vmbr0']);
    $this->server->update([
        'network_interface_id' => $bridge->id,
        'vmid' => 100,
        'cpu' => 2,
        'memory' => 2 * RESTORE_GIB,
        'disk' => 20 * RESTORE_GIB,
    ]);

    // From before the panel kept the time a disk was added.
    $this->server->disks()->create(['storage_id' => $this->server->storage_id, 'size' => 20 * RESTORE_GIB, 'interface' => 'scsi0', 'is_primary' => true, 'disk_index' => 0])
        ->forceFill(['created_at' => null])->save();

    $this->backup = Backup::factory()->for($this->server)->create([
        'storage_id' => $this->server->storage_id,
        'is_locked' => false,
        'created_at' => now()->subDay(),
    ]);
});

afterEach(fn () => Sleep::fake(false));

function secondaryDisk(Server $server, string $slot, int $gib, mixed $createdAt): ServerDisk
{
    $disk = $server->disks()->create([
        'storage_id' => $server->storage_id,
        'size' => $gib * RESTORE_GIB,
        'interface' => $slot,
        'is_primary' => false,
        'disk_index' => $server->disks()->count(),
    ]);
    $disk->forceFill(['created_at' => $createdAt])->save();

    return $disk;
}

function requestRestore(array $payload = [])
{
    return test()->actingAs(test()->user)
        ->postJson('/api/client/v1/servers/'.test()->server->uuid.'/backups/'.test()->backup->uuid.'/restore', $payload);
}

/** Runs the last job of a kind that was queued, the way a worker would. */
function runRestoreJob(string $class): object
{
    $job = Queue::pushed($class)->last()->withFakeQueueInteractions();
    app()->call([$job, 'handle']);

    return $job;
}

/** Asks for the restore and runs the jobs behind it to the end. */
function restoreToTheEnd(): void
{
    requestRestore()->assertNoContent();
    app()->call([Queue::pushed(MonitorBackupRestorationJob::class)->last(), 'handle']);

    foreach (Queue::pushed(ApplyRestoredSettingsJob::class) as $job) {
        app()->call([$job, 'handle']);
    }

    test()->server->refresh();
}

describe('disks', function (): void {
    it('keeps a disk added after the backup, in its old slot', function (): void {
        $added = secondaryDisk($this->server, 'scsi1', 10, now()->subHour());
        $guest = (new FakeGuest(
            config: ['scsi0' => 'local-lvm:vm-100-disk-0,size=20G', 'scsi1' => 'local-lvm:vm-100-disk-1,discard=on,size=10G'],
            backup: ['scsi0' => 'local-lvm:vm-100-disk-0,size=20G'],
        ))->fake();

        restoreToTheEnd();

        expect($guest->deleted)->toBe(['local-lvm:vm-100-disk-0'])
            ->and($guest->disks())->toBe([
                'scsi0' => 'local-lvm:vm-100-disk-0,size=20G',
                'scsi1' => 'local-lvm:vm-100-disk-1,discard=on,size=10G',
            ])
            ->and($this->server->disks()->count())->toBe(2)
            ->and($added->fresh())->interface->toBe('scsi1')->size->toBe(10 * RESTORE_GIB)
            ->and($this->server->lifecycle)->toBe(ServerLifecycle::READY)
            ->and($this->server->deployments()->sole())
            ->status->toBe(DeploymentStatus::COMPLETED)
            ->context->toBe(['backup' => ['id' => $this->backup->id, 'uuid' => $this->backup->uuid, 'name' => $this->backup->name]]);
    });

    it('says before a restore whether a disk was added after the backup', function (int $hours, bool $expected): void {
        secondaryDisk($this->server, 'scsi1', 10, $this->backup->created_at->addHours($hours));

        $this->actingAs($this->user)->getJson("/api/client/v1/servers/{$this->server->uuid}/backups")
            ->assertOk()
            ->assertJsonPath('data.0.has_newer_disks', $expected);
    })->with([
        'added after' => [1, true],
        'added before' => [-1, false],
    ]);

    it('moves a newer disk to the next slot when the backup has another one in its slot', function (): void {
        // The first one was deleted after the backup, and a new one took its slot and,
        // on LVM, its volume name.
        $added = secondaryDisk($this->server, 'scsi1', 10, now()->subHour());
        $guest = (new FakeGuest(
            config: ['scsi0' => 'local-lvm:vm-100-disk-0,size=20G', 'scsi1' => 'local-lvm:vm-100-disk-1,size=10G'],
            backup: ['scsi0' => 'local-lvm:vm-100-disk-0,size=20G', 'scsi1' => 'local-lvm:vm-100-disk-5,size=5G'],
        ))->fake();

        restoreToTheEnd();

        expect($guest->deleted)->toBe(['local-lvm:vm-100-disk-0'])
            ->and($guest->disks())->toBe([
                'scsi0' => 'local-lvm:vm-100-disk-0,size=20G',
                'scsi1' => 'local-lvm:vm-100-disk-5,size=5G',
                'scsi2' => 'local-lvm:vm-100-disk-1,size=10G',
            ])
            ->and($added->fresh()->interface)->toBe('scsi2')
            ->and($this->server->disks()->where('interface', 'scsi1')->sole()->size)->toBe(5 * RESTORE_GIB);
    });

    it('lists a disk that was deleted after the backup again', function (): void {
        $guest = (new FakeGuest(
            config: ['scsi0' => 'local-lvm:vm-100-disk-0,size=20G'],
            backup: ['scsi0' => 'local-lvm:vm-100-disk-0,size=20G', 'scsi1' => 'local-lvm:vm-100-disk-1,size=5G'],
        ))->fake();

        restoreToTheEnd();

        $returned = $this->server->disks()->where('interface', 'scsi1')->sole();

        expect($returned)
            ->size->toBe(5 * RESTORE_GIB)
            ->is_primary->toBeFalse()
            ->storage_id->toBe($this->server->storage_id)
            // Older than the backup, so restoring it a second time replaces the disk
            // instead of keeping two.
            ->and($returned->created_at->lessThan($this->backup->created_at))->toBeTrue();

        Queue::fake();
        restoreToTheEnd();

        expect($guest->disks())->toHaveCount(2)
            ->and($this->server->disks()->count())->toBe(2);
    });

    it('grows a disk that was resized after the backup back to its current size', function (): void {
        $data = secondaryDisk($this->server, 'scsi1', 30, now()->subWeek());
        $guest = (new FakeGuest(
            config: ['scsi0' => 'local-lvm:vm-100-disk-0,size=20G', 'scsi1' => 'local-lvm:vm-100-disk-1,size=30G'],
            backup: ['scsi0' => 'local-lvm:vm-100-disk-0,size=15G', 'scsi1' => 'local-lvm:vm-100-disk-1,size=10G'],
        ))->fake();

        restoreToTheEnd();

        expect($guest->disks())->toBe([
            'scsi0' => 'local-lvm:vm-100-disk-0,size=20G',
            'scsi1' => 'local-lvm:vm-100-disk-1,size=30G',
        ])
            ->and($data->fresh()->size)->toBe(30 * RESTORE_GIB)
            ->and($this->server->disk)->toBe(20 * RESTORE_GIB);
    });

    it('records a system disk that was larger in the backup, and deletes the one it replaced elsewhere', function (): void {
        $guest = (new FakeGuest(
            config: ['scsi0' => 'local-lvm:vm-100-disk-0,size=20G'],
            backup: ['virtio0' => 'local-lvm:vm-100-disk-9,size=40G', 'boot' => 'order=virtio0'],
        ))->fake();

        restoreToTheEnd();

        expect($guest->disks())->toBe(['virtio0' => 'local-lvm:vm-100-disk-9,size=40G'])
            ->and($guest->deleted)->toBe(['local-lvm:vm-100-disk-0'])
            ->and($this->server->disk)->toBe(40 * RESTORE_GIB)
            ->and($this->server->disks()->sole())
            ->interface->toBe('virtio0')
            ->is_primary->toBeTrue()
            ->size->toBe(40 * RESTORE_GIB);
    });

    it('takes an older disk for the backup\'s only when the volume is the same', function (): void {
        secondaryDisk($this->server, 'scsi1', 5, null);
        $guest = (new FakeGuest(
            config: ['scsi0' => 'local-lvm:vm-100-disk-0,size=20G', 'scsi1' => 'local-lvm:vm-100-disk-2,size=5G'],
            backup: ['scsi0' => 'local-lvm:vm-100-disk-0,size=20G', 'scsi1' => 'local-lvm:vm-100-disk-1,size=5G'],
        ))->fake();

        restoreToTheEnd();

        expect($guest->deleted)->toBe(['local-lvm:vm-100-disk-0'])
            ->and($guest->disks()['scsi2'])->toBe('local-lvm:vm-100-disk-2,size=5G');
    });
});

describe('plan, network and firewall', function (): void {
    it('gives the server its own back', function (): void {
        $address = Address::factory()->create(['server_id' => $this->server->id, 'state' => AddressState::Assigned]);
        $this->server->update(['primary_ipv4_address_id' => $address->id]);

        $rules = [
            ['type' => 'group', 'action' => 'convoy-policy', 'enable' => 1],
            ['type' => 'in', 'action' => 'ACCEPT', 'proto' => 'tcp', 'dport' => '22', 'enable' => 1],
            ['type' => 'in', 'action' => 'DROP', 'enable' => 1],
        ];
        $guest = (new FakeGuest(
            config: ['scsi0' => 'local-lvm:vm-100-disk-0,size=20G'],
            backup: [
                'scsi0' => 'local-lvm:vm-100-disk-0,size=20G',
                'cores' => 8,
                'memory' => '8192',
                'net0' => 'virtio=BC:24:11:00:00:01,bridge=vmbr9,tag=40',
                'ipconfig0' => 'ip=203.0.113.9/24,gw=203.0.113.1',
                'name' => 'before',
            ],
        ))->fake();
        $guest->firewall = [
            'rules' => $rules,
            'aliases' => [['name' => 'office', 'cidr' => '198.51.100.0/24']],
            'options' => ['enable' => 1, 'ipfilter' => 1, 'policy_in' => 'DROP', 'policy_out' => 'ACCEPT'],
        ];
        $guest->backupFirewall = [
            'rules' => [['type' => 'in', 'action' => 'ACCEPT', 'enable' => 1]],
            'aliases' => [['name' => 'old', 'cidr' => '192.0.2.0/24']],
            'options' => ['enable' => 0, 'policy_in' => 'ACCEPT', 'dhcp' => 1],
        ];

        restoreToTheEnd();

        expect($guest->config)
            ->cores->toBe(2)
            ->memory->toEqual(2048)
            ->name->toBe($this->server->hostname)
            ->net0->toContain('bridge=vmbr0')
            ->ipconfig0->toContain("ip={$address->ip}/")
            ->and($guest->firewall['rules'])->toBe($rules)
            ->and($guest->firewall['aliases'])->toBe([['name' => 'office', 'cidr' => '198.51.100.0/24']])
            ->and($guest->firewall['options'])->toEqual(['enable' => 1, 'ipfilter' => 1, 'policy_in' => 'DROP', 'policy_out' => 'ACCEPT']);
    });

    it('puts hardware settings an administrator changed back', function (): void {
        $this->server->update(['hardware_overrides' => ['cpu' => 'host']]);
        $guest = (new FakeGuest(
            config: ['scsi0' => 'local-lvm:vm-100-disk-0,size=20G', 'cpu' => 'host'],
            backup: ['scsi0' => 'local-lvm:vm-100-disk-0,size=20G', 'cpu' => 'kvm64'],
        ))->fake();

        restoreToTheEnd();

        expect($guest->config['cpu'])->toBe('host');
    });
});

describe('refusals', function (): void {
    it('refuses a restore whose disks would not fit, before touching the server', function (): void {
        $guest = (new FakeGuest(
            config: ['scsi0' => 'local-lvm:vm-100-disk-0,size=20G'],
            backup: ['scsi0' => 'local-lvm:vm-100-disk-0,size=20G', 'scsi1' => 'local-lvm:vm-100-disk-1,size=50G'],
        ))->fake();
        $guest->free = 40 * RESTORE_GIB;

        requestRestore()
            ->assertConflict()
            ->assertJsonPath('message', "The server's disks wouldn't fit on its node's storage after this restore, so it wasn't started. The server wasn't changed.");

        expect($guest->calls)->toBe([])
            ->and($this->server->fresh()->lifecycle)->toBe(ServerLifecycle::READY)
            ->and($this->server->deployments()->count())->toBe(0);
    });

    it('refuses a backup with a disk on a storage the node does not have', function (): void {
        $guest = (new FakeGuest(
            config: ['scsi0' => 'local-lvm:vm-100-disk-0,size=20G'],
            backup: ['scsi0' => 'gone:vm-100-disk-0,size=20G'],
        ))->fake();

        requestRestore()->assertConflict();

        expect($guest->calls)->toBe([]);
    });

    it('says when the backup was left on the node the server moved from', function (): void {
        $this->node->storages()->detach($this->backup->storage_id);
        $guest = (new FakeGuest(['scsi0' => 'local-lvm:vm-100-disk-0,size=20G'], ['scsi0' => 'local-lvm:vm-100-disk-0,size=20G']))->fake();

        requestRestore()
            ->assertConflict()
            ->assertJsonPath('message', "This backup's file isn't on the server's node, so it can't be restored. That happens when the server has moved to another node since the backup.");

        expect($guest->calls)->toBe([]);
    });

    it('says the same when both nodes have a storage by that name', function (): void {
        $guest = (new FakeGuest(['scsi0' => 'local-lvm:vm-100-disk-0,size=20G'], ['scsi0' => 'local-lvm:vm-100-disk-0,size=20G']))->fake();
        $guest->refuse = ['GET /vzdump/extractconfig' => "no such volume 'local:backup/x.vma.zst'"];

        requestRestore()->assertConflict();

        expect($guest->calls)->toBe([]);
    });

    it('puts a detached disk back when the restore does not start', function (): void {
        secondaryDisk($this->server, 'scsi1', 10, now()->subHour());
        $guest = (new FakeGuest(
            config: ['scsi0' => 'local-lvm:vm-100-disk-0,size=20G', 'scsi1' => 'local-lvm:vm-100-disk-1,size=10G'],
            backup: ['scsi0' => 'local-lvm:vm-100-disk-0,size=20G', 'scsi1' => 'local-lvm:vm-100-disk-5,size=5G'],
        ))->fake();
        $guest->refuse = ['POST /qemu' => 'storage offline'];

        requestRestore()->assertServerError();

        expect($guest->disks())->toBe([
            'scsi0' => 'local-lvm:vm-100-disk-0,size=20G',
            'scsi1' => 'local-lvm:vm-100-disk-1,size=10G',
        ])
            ->and($this->server->fresh()->lifecycle)->toBe(ServerLifecycle::READY);
    });
});

describe('when the settings cannot be applied', function (): void {
    beforeEach(function (): void {
        $this->guest = (new FakeGuest(
            config: ['scsi0' => 'local-lvm:vm-100-disk-0,size=20G'],
            backup: ['scsi0' => 'local-lvm:vm-100-disk-0,size=20G', 'cores' => 8],
        ))->fake();
        $this->guest->firewall['rules'] = [['type' => 'in', 'action' => 'DROP', 'enable' => 1]];

        requestRestore()->assertNoContent();
        app()->call([Queue::pushed(MonitorBackupRestorationJob::class)->sole(), 'handle']);

        $this->guest->refuse = ['PUT /firewall/options' => 'node is down'];
        $this->job = Queue::pushed(ApplyRestoredSettingsJob::class)->sole();
        $this->error = null;

        try {
            app()->call([$this->job, 'handle']);
        } catch (Throwable $e) {
            $this->error = $e;
        }
    });

    it('keeps the server restoring while it retries', function (): void {
        expect($this->error)->not->toBeNull()
            ->and($this->server->fresh()->lifecycle)->toBe(ServerLifecycle::RESTORING_BACKUP)
            ->and($this->server->deployments()->sole()->status)->toBe(DeploymentStatus::RUNNING);

        // Not even on the admin API: Proxmox would run it with the backup's network.
        $this->actingAs(admin())
            ->postJson("/api/admin/servers/{$this->server->id}/power", ['command' => 'start'])
            ->assertConflict();

        $this->guest->refuse = [];
        app()->call([$this->job, 'handle']);

        expect($this->server->fresh())
            ->lifecycle->toBe(ServerLifecycle::READY)
            ->flag_reason->toBeNull();
    });

    it('fails the deployment, flags the server and will not start it', function (): void {
        $this->job->failed($this->error);

        expect($this->server->fresh())
            ->lifecycle->toBe(ServerLifecycle::READY)
            ->flag_reason->toBe(ServerFlagReason::RESTORE_INCOMPLETE)
            ->and($this->server->deployments()->sole()->status)->toBe(DeploymentStatus::FAILED);

        $steps = $this->getJson("/api/client/v1/servers/{$this->server->uuid}/deployment")
            ->assertJsonPath('data.status', 'failed')
            ->json('data.steps');

        expect($steps[0]['status'])->toBe('completed')
            ->and($steps[1]['error_reason'])->toContain("The backup was restored, but the server's plan, network and firewall settings weren't applied");

        $this->postJson("/api/client/v1/servers/{$this->server->uuid}/power", ['command' => 'start'])->assertConflict();

        expect(collect($this->guest->calls)->filter(fn (string $call) => str_contains($call, 'status/start')))->toBeEmpty();
    });

    it('applies them when an administrator asks again', function (): void {
        $this->job->failed($this->error);
        $this->guest->refuse = [];
        Queue::fake();

        $this->actingAs(admin())
            ->postJson("/api/admin/servers/{$this->server->uuid}/backups/apply-settings")
            ->assertNoContent();

        app()->call([Queue::pushed(ApplyRestoredSettingsJob::class)->sole(), 'handle']);

        expect($this->server->fresh())
            ->lifecycle->toBe(ServerLifecycle::READY)
            ->flag_reason->toBeNull()
            ->and($this->guest->config['cores'])->toBe(2)
            ->and($this->guest->firewall['rules'])->toBe([['type' => 'in', 'action' => 'DROP', 'enable' => 1]])
            ->and($this->server->deployments()->sole()->status)->toBe(DeploymentStatus::COMPLETED);

        $this->postJson("/api/admin/servers/{$this->server->uuid}/backups/apply-settings")->assertConflict();
    });

    it('keeps the server\'s own firewall when it is restored again', function (): void {
        $this->job->failed($this->error);
        $this->guest->refuse = [];
        $this->guest->firewall['rules'] = [];
        Queue::fake();

        restoreToTheEnd();

        expect($this->guest->firewall['rules'])->toBe([['type' => 'in', 'action' => 'DROP', 'enable' => 1]])
            ->and($this->server->flag_reason)->toBeNull();
    });

    it('flags a server whose follow-up job was lost', function (): void {
        $this->server->deployments()->sole()->update(['started_at' => now()->subDays(2)]);

        $this->artisan('maintenance:prune-deployments', ['--stuck-age' => 1440, '--retention-period' => 0])->assertSuccessful();

        expect($this->server->fresh())
            ->lifecycle->toBe(ServerLifecycle::READY)
            ->flag_reason->toBe(ServerFlagReason::RESTORE_INCOMPLETE);
    });
});

describe('a server whose VM is gone', function (): void {
    beforeEach(function (): void {
        $this->data = secondaryDisk($this->server, 'scsi1', 30, now()->subWeek());
        $this->lost = secondaryDisk($this->server, 'scsi2', 5, now()->subHour());
        $this->guest = (new FakeGuest(
            config: [],
            backup: ['scsi0' => 'local-lvm:vm-100-disk-0,size=20G', 'scsi1' => 'local-lvm:vm-100-disk-1,size=10G'],
        ))->fake();
        $this->guest->exists = false;
        $this->guest->backupFirewall['rules'] = [['type' => 'in', 'action' => 'ACCEPT', 'comment' => 'from the backup']];
    });

    it('is made again from the backup', function (): void {
        restoreToTheEnd();

        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && str_ends_with($request->url(), '/qemu')
            // Nothing is there to overwrite, so Proxmox may refuse a VMID that isn't free.
            && array_keys($request->data()) === ['vmid', 'archive']);
        expect($this->server->lifecycle)->toBe(ServerLifecycle::READY)
            ->and($this->server->deployments()->sole()->status)->toBe(DeploymentStatus::COMPLETED)
            ->and($this->guest->disks())->toBe([
                'scsi0' => 'local-lvm:vm-100-disk-0,size=20G',
                // It had grown since the backup.
                'scsi1' => 'local-lvm:vm-100-disk-1,size=30G',
            ])
            ->and($this->data->fresh()->interface)->toBe('scsi1')
            ->and($this->lost->fresh())->toBeNull()
            ->and($this->guest->firewall['rules'])->toHaveCount(1);
    });

    it('is left alone when something else has its VMID', function (): void {
        $this->guest->refuse = ['POST /qemu' => "unable to restore VM 100 - VM 100 already exists on node 'other'"];

        requestRestore()->assertConflict()->assertJsonPath('code', 'vmid_in_use');

        expect($this->server->fresh()->lifecycle)->toBe(ServerLifecycle::READY)
            ->and($this->server->deployments()->count())->toBe(0);
    });
});

describe('a running server', function (): void {
    beforeEach(function (): void {
        $this->guest = (new FakeGuest(
            config: ['scsi0' => 'local-lvm:vm-100-disk-0,size=20G'],
            backup: ['scsi0' => 'local-lvm:vm-100-disk-0,size=20G'],
        ))->fake();
        $this->guest->isRunning = true;

        $this->run = runRestoreJob(...);
        $this->powerCalls = fn () => array_values(array_filter($this->guest->calls, fn (string $call) => str_contains($call, 'status/')));
        $this->steps = fn () => $this->server->deployments()->sole()->steps()->orderBy('sequence')->get()
            ->map(fn (DeploymentStep $step) => [$step->name, $step->status->value])->all();
    });

    it('has to be shut down first', function (): void {
        requestRestore()->assertConflict()->assertJsonPath('code', 'server_not_stopped');
        requestRestore(['shut_down' => false])->assertConflict();

        expect(($this->powerCalls)())->toBe([]);
    });

    it('is not shut down while it is paused, and stays as it is', function (): void {
        $this->guest->isPaused = true;

        requestRestore(['shut_down' => true])->assertConflict()->assertJsonPath('code', 'server_paused');

        expect($this->server->fresh()->lifecycle)->toBe(ServerLifecycle::READY)
            ->and($this->server->deployments()->count())->toBe(0)
            ->and(($this->powerCalls)())->toBe([]);
    });

    it('shuts down, is restored and starts again', function (): void {
        $this->guest->shutsDown = false;

        requestRestore(['shut_down' => true])->assertNoContent();

        expect($this->server->fresh()->lifecycle)->toBe(ServerLifecycle::RESTORING_BACKUP)
            ->and(($this->steps)())->toBe([
                ['shut-down-vm', 'running'], ['restore-backup', 'pending'], ['apply-settings', 'pending'], ['start-vm', 'pending'],
            ]);

        // Still shutting down.
        ($this->run)(ShutDownForRestoreJob::class)->assertReleased(3);
        Queue::assertNotPushed(MonitorBackupRestorationJob::class);

        $this->guest->isRunning = false;
        ($this->run)(ShutDownForRestoreJob::class)->assertNotReleased();
        ($this->run)(MonitorBackupRestorationJob::class);
        ($this->run)(ApplyRestoredSettingsJob::class);

        expect($this->server->fresh()->lifecycle)->toBe(ServerLifecycle::RESTORING_BACKUP);

        ($this->run)(SendPowerCommandJob::class);
        app()->call([new CompleteDeploymentJob($this->server->deployments()->sole()), 'handle']);

        expect($this->server->fresh()->lifecycle)->toBe(ServerLifecycle::READY)
            ->and(($this->powerCalls)())->toBe(['POST status/shutdown', 'POST status/start'])
            ->and(array_column(($this->steps)(), 1))->each->toBe('completed');

        $this->getJson("/api/client/v1/servers/{$this->server->uuid}/deployment")
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.backup_name', $this->backup->name)
            ->assertJsonPath('data.should_start_on_completion', true);
    });

    it('restores only once when the job runs twice', function (): void {
        requestRestore(['shut_down' => true])->assertNoContent();
        ($this->run)(ShutDownForRestoreJob::class);
        ($this->run)(ShutDownForRestoreJob::class);

        expect(array_filter($this->guest->calls, fn (string $call) => str_ends_with($call, '/qemu')))->toHaveCount(1);
    });

    it('is not restored when it does not shut down in time', function (): void {
        $this->guest->shutsDown = false;
        requestRestore(['shut_down' => true])->assertNoContent();

        $this->travel(ServerPowerLockService::TTL_SECONDS + ProxmoxPowerClient::SHUTDOWN_TIMEOUT + 1)->seconds();
        $job = ($this->run)(ShutDownForRestoreJob::class)->assertFailedWith(ServerStillRunningException::class);
        $job->failed($job->job->failedWith);

        expect($this->server->fresh()->lifecycle)->toBe(ServerLifecycle::READY)
            ->and(($this->steps)())->toBe([['shut-down-vm', 'failed']])
            ->and(($this->powerCalls)())->toBe(['POST status/shutdown'])
            ->and(AuditLog::query()->where('event', AuditEvent::SERVER_BACKUP_RESTORE_FAILED)->sole()->properties->all())
            ->toBe(['backup' => $this->backup->name, 'error_code' => 'still_running']);

        $this->getJson("/api/client/v1/servers/{$this->server->uuid}/deployment")
            ->assertJsonPath('data.status', 'failed')
            ->assertJsonPath('data.steps.0.error_reason', "The server didn't shut down within 5 minutes. Nothing was restored.");

        Queue::assertNotPushed(MonitorBackupRestorationJob::class);
    });

    it('is not restored when its shutdown fails, and says why', function (): void {
        $this->guest->shutsDown = false;
        requestRestore(['shut_down' => true])->assertNoContent();

        $this->travel(12)->seconds();
        $this->guest->shutdownExit = "can't lock file '/var/lock/qemu-server/lock-100.conf' - got timeout";
        $job = ($this->run)(ShutDownForRestoreJob::class)->assertFailedWith(PowerActionRefusedException::class);
        $job->failed($job->job->failedWith);

        $this->getJson("/api/client/v1/servers/{$this->server->uuid}/deployment")
            ->assertJsonPath('data.status', 'failed')
            ->assertJsonPath('data.steps.0.error_code', 'guest_locked')
            ->assertJsonPath('data.steps.0.error_reason', 'The server was busy with another task on its node, such as a backup. Nothing was restored.')
            ->assertJsonPath('data.steps.0.error_message', null);
        expect(($this->powerCalls)())->toBe(['POST status/shutdown']);
    });

    it('starts again when the backup is gone by the time it is off', function (): void {
        requestRestore(['shut_down' => true])->assertNoContent();
        $this->backup->delete();

        $job = ($this->run)(ShutDownForRestoreJob::class)->assertFailedWith(BackupArchiveMissingException::class);
        $job->failed($job->job->failedWith);

        expect($this->server->fresh()->lifecycle)->toBe(ServerLifecycle::READY)
            ->and($this->guest->isRunning)->toBeTrue()
            ->and(($this->steps)())->toBe([['shut-down-vm', 'completed'], ['restore-backup', 'failed']]);

        $reason = $this->getJson("/api/client/v1/servers/{$this->server->uuid}/deployment")->json('data.steps.1.error_reason');
        expect($reason)->toEndWith('Nothing was restored.');
    });

    it('starts again when Proxmox refuses the restore', function (): void {
        requestRestore(['shut_down' => true])->assertNoContent();
        $this->guest->restoreExit = "can't lock file '/var/lock/qemu-server/lock-100.conf' - got timeout";
        ($this->run)(ShutDownForRestoreJob::class);
        ($this->run)(MonitorBackupRestorationJob::class);

        expect($this->guest->isRunning)->toBeTrue()
            ->and(($this->steps)())->toBe([['shut-down-vm', 'completed'], ['restore-backup', 'failed']]);
    });

    it('is not touched when another VM took its place while it shut down', function (): void {
        requestRestore(['shut_down' => true])->assertNoContent();
        $this->guest->config['smbios1'] = 'uuid=99999999-4b5e-48b5-bc59-83a7ce139fbd';

        $job = ($this->run)(ShutDownForRestoreJob::class)->assertFailedWith(GuestIdentityException::class);
        $job->failed($job->job->failedWith);

        expect(($this->powerCalls)())->toBe(['POST status/shutdown'])
            ->and($this->server->fresh()->lifecycle)->toBe(ServerLifecycle::READY);
    });

    it('can be forced off while it shuts down, but not started', function (): void {
        $this->guest->shutsDown = false;
        requestRestore(['shut_down' => true])->assertNoContent();
        $url = "/api/client/v1/servers/{$this->server->uuid}/power";

        $this->postJson($url, ['command' => 'start'])->assertConflict()->assertJsonPath('code', 'server_busy');
        $this->postJson($url, ['command' => 'kill'])->assertNoContent();

        ($this->run)(ShutDownForRestoreJob::class)->assertNotReleased();
        Queue::assertPushed(MonitorBackupRestorationJob::class);
    });

    it('needs the permission to stop it', function (): void {
        $this->user = subuser($this->server, [ServerPermission::BACKUP_READ, ServerPermission::BACKUP_RESTORE]);

        requestRestore(['shut_down' => true])->assertForbidden();
        requestRestore()->assertConflict();
    });
});

describe('a restore whose request is not answered', function (): void {
    beforeEach(function (): void {
        secondaryDisk($this->server, 'scsi1', 10, now()->subHour());
        $this->guest = (new FakeGuest(
            config: ['scsi0' => 'local-lvm:vm-100-disk-0,size=20G', 'scsi1' => 'local-lvm:vm-100-disk-1,size=10G'],
            backup: ['scsi0' => 'local-lvm:vm-100-disk-0,size=20G', 'cores' => 8],
        ))->fake();
        $this->look = fn () => runRestoreJob(FindRestoreTaskJob::class);
        $this->restoresAsked = fn () => count(array_filter($this->guest->calls, fn (string $call) => str_ends_with($call, '/qemu')));
    });

    it('is followed when Proxmox started it all the same', function (): void {
        $this->guest->startsUnanswered = true;

        requestRestore()->assertNoContent();
        expect($this->server->fresh()->lifecycle)->toBe(ServerLifecycle::RESTORING_BACKUP);
        Queue::assertNotPushed(MonitorBackupRestorationJob::class);

        ($this->look)()->assertNotReleased();
        runRestoreJob(MonitorBackupRestorationJob::class);
        runRestoreJob(ApplyRestoredSettingsJob::class);

        expect($this->server->fresh())
            ->lifecycle->toBe(ServerLifecycle::READY)
            ->flag_reason->toBeNull()
            ->and($this->guest->config['cores'])->toBe(2)
            ->and($this->guest->disks()['scsi1'])->toBe('local-lvm:vm-100-disk-1,size=10G')
            ->and($this->server->deployments()->sole()->status)->toBe(DeploymentStatus::COMPLETED);
    });

    it('is given up when Proxmox has not started it after two minutes', function (): void {
        // An earlier one isn't mistaken for it.
        restoreToTheEnd();
        $this->travel(1)->minutes();
        $this->guest->startsUnanswered = false;

        requestRestore()->assertNoContent();
        ($this->look)()->assertReleased(10);
        expect($this->server->fresh()->lifecycle)->toBe(ServerLifecycle::RESTORING_BACKUP);

        $this->travel(2)->minutes();
        ($this->look)()->assertNotReleased();

        expect($this->server->fresh())
            ->lifecycle->toBe(ServerLifecycle::READY)
            ->flag_reason->toBeNull()
            ->and($this->guest->disks()['scsi1'])->toBe('local-lvm:vm-100-disk-1,size=10G')
            // It was off before.
            ->and($this->guest->calls)->not->toContain('POST status/start')
            ->and(AuditLog::query()->where('event', AuditEvent::SERVER_BACKUP_RESTORE_FAILED)->count())->toBe(1);

        $this->getJson("/api/client/v1/servers/{$this->server->uuid}/deployment")
            ->assertJsonPath('data.status', 'failed')
            ->assertJsonPath('data.steps.0.error_reason', "Convoy couldn't reach the server's node. Nothing was restored.");
    });

    it('keeps the server closed for as long as the node cannot say', function (): void {
        $this->guest->startsUnanswered = true;
        requestRestore()->assertNoContent();

        $this->guest->isAway = true;
        $this->travel(3)->hours();
        ($this->look)()->assertReleased(30);

        expect($this->server->fresh()->lifecycle)->toBe(ServerLifecycle::RESTORING_BACKUP)
            ->and($this->server->deployments()->sole()->status)->toBe(DeploymentStatus::RUNNING);

        $this->guest->isAway = false;
        ($this->look)()->assertNotReleased();
        Queue::assertPushed(MonitorBackupRestorationJob::class, fn ($job) => $job->upid === 'UPID:node:restore:1');
    });

    it('is not asked for again when the server was shut down for it', function (bool $starts): void {
        $this->guest->isRunning = true;
        $this->guest->startsUnanswered = $starts;
        requestRestore(['shut_down' => true])->assertNoContent();

        runRestoreJob(ShutDownForRestoreJob::class)->assertNotFailed();
        $job = runRestoreJob(ShutDownForRestoreJob::class)->assertNotFailed();
        // The worker was killed too often, for example.
        $job->failed(new RuntimeException('attempted too many times'));

        expect(($this->restoresAsked)())->toBe(1)
            ->and($this->guest->isRunning)->toBeFalse()
            ->and($this->server->fresh()->lifecycle)->toBe(ServerLifecycle::RESTORING_BACKUP);

        $this->travel(2)->minutes();
        ($this->look)()->assertNotReleased();

        // One that wasn't started leaves the server as it was, so it runs again.
        expect($this->guest->isRunning)->toBe(! $starts)
            ->and($this->server->fresh()->lifecycle)->toBe($starts ? ServerLifecycle::RESTORING_BACKUP : ServerLifecycle::READY);
    })->with(['started' => true, 'not started' => false]);
});

describe('a restore whose job was lost', function (): void {
    beforeEach(function (): void {
        $this->guest = (new FakeGuest(
            config: ['scsi0' => 'local-lvm:vm-100-disk-0,size=20G'],
            backup: ['scsi0' => 'local-lvm:vm-100-disk-0,size=20G', 'cores' => 8],
        ))->fake();
        // Redis lost its data, and the locks of the jobs with it.
        $this->loseJobs = function (): void {
            Queue::fake();
            Cache::flush();
        };
        $this->resume = fn () => $this->artisan('maintenance:resume-lost-restores')->assertSuccessful();
    });

    it('is taken on from every step', function (): void {
        $this->guest->isRunning = true;
        requestRestore(['shut_down' => true])->assertNoContent();

        // Its job is still there, or may be on its way.
        ($this->resume)();
        $this->travel(6)->minutes();
        ($this->resume)();
        Queue::assertPushedTimes(ShutDownForRestoreJob::class, 1);

        foreach ([ShutDownForRestoreJob::class, MonitorBackupRestorationJob::class, ApplyRestoredSettingsJob::class] as $class) {
            ($this->loseJobs)();
            ($this->resume)();
            runRestoreJob($class);
        }

        // Only the start is left, which gets a while before it counts as lost.
        ($this->loseJobs)();
        ($this->resume)();
        Queue::assertNothingPushed();
        $this->travel(16)->minutes();
        ($this->resume)();
        runRestoreJob(ApplyRestoredSettingsJob::class);
        runRestoreJob(SendPowerCommandJob::class);
        app()->call([new CompleteDeploymentJob($this->server->deployments()->sole()), 'handle']);

        expect($this->server->fresh())
            ->lifecycle->toBe(ServerLifecycle::READY)
            ->flag_reason->toBeNull()
            ->and($this->guest->config['cores'])->toBe(2)
            ->and($this->guest->isRunning)->toBeTrue();

        Queue::fake();
        ($this->resume)();
        Queue::assertNothingPushed();
    });

    it('is followed again by the job that started it', function (): void {
        $this->guest->isRunning = true;
        requestRestore(['shut_down' => true])->assertNoContent();
        runRestoreJob(ShutDownForRestoreJob::class);
        $job = Queue::pushed(ShutDownForRestoreJob::class)->last();

        // The worker was killed between the two.
        ($this->loseJobs)();
        app()->call([$job, 'handle']);

        Queue::assertPushed(MonitorBackupRestorationJob::class, fn ($job) => $job->upid === 'UPID:node:restore:1');
    });

    it('is seen to its end only once', function (): void {
        requestRestore()->assertNoContent();
        runRestoreJob(MonitorBackupRestorationJob::class);
        Cache::flush();
        runRestoreJob(MonitorBackupRestorationJob::class);

        Queue::assertPushedTimes(ApplyRestoredSettingsJob::class, 1);
    });

    it('leaves a server that cannot be started when it is given up after a day', function (bool $isAnswered): void {
        $this->guest->startsUnanswered = $isAnswered ? null : true;
        requestRestore()->assertNoContent();
        $this->travel(2)->days();

        $this->artisan('maintenance:prune-deployments', ['--stuck-age' => 1440, '--retention-period' => 0])->assertSuccessful();

        expect($this->server->fresh())
            ->lifecycle->toBe(ServerLifecycle::READY)
            ->flag_reason->toBe(ServerFlagReason::RESTORE_INCOMPLETE);
        $this->getJson("/api/client/v1/servers/{$this->server->uuid}/deployment")
            ->assertJsonPath('data.steps.0.error_reason', "The node didn't finish in time. The server's disks may have been changed.");
    })->with(['followed' => true, 'never found' => false]);

    it('does not begin long after it was asked for', function (): void {
        $this->guest->isRunning = true;
        requestRestore(['shut_down' => true])->assertNoContent();
        expect($this->guest->isRunning)->toBeFalse();

        // What a backup of the panel brings back, made while the server shut down.
        $this->travel(1)->days();
        ($this->loseJobs)();
        ($this->resume)();
        runRestoreJob(ShutDownForRestoreJob::class)->assertNotReleased();

        expect(array_filter($this->guest->calls, fn (string $call) => str_ends_with($call, '/qemu')))->toBe([])
            ->and($this->server->fresh())
            ->lifecycle->toBe(ServerLifecycle::READY)
            ->flag_reason->toBeNull();
        $this->getJson("/api/client/v1/servers/{$this->server->uuid}/deployment")
            ->assertJsonPath('data.status', 'failed')
            ->assertJsonPath('data.steps.0.error_reason', "The node didn't finish in time. Nothing was restored.");
    });

    it('leaves a server alone that was never restored', function (): void {
        $this->guest->isRunning = true;
        $this->guest->shutsDown = false;
        requestRestore(['shut_down' => true])->assertNoContent();
        $this->travel(2)->days();

        $this->artisan('maintenance:prune-deployments', ['--stuck-age' => 1440, '--retention-period' => 0])->assertSuccessful();

        expect($this->server->fresh())
            ->lifecycle->toBe(ServerLifecycle::READY)
            ->flag_reason->toBeNull();
    });
});

it('puts newer disks and the firewall back after a restore that failed', function (): void {
    $added = secondaryDisk($this->server, 'scsi1', 10, now()->subHour());
    $guest = (new FakeGuest(
        config: ['scsi0' => 'local-lvm:vm-100-disk-0,size=20G', 'scsi1' => 'local-lvm:vm-100-disk-1,size=10G'],
        backup: ['scsi0' => 'local-lvm:vm-100-disk-0,size=20G', 'scsi1' => 'local-lvm:vm-100-disk-5,size=5G'],
    ))->fake();
    $guest->firewall['rules'] = [['type' => 'in', 'action' => 'DROP', 'enable' => 1]];
    $guest->restoreExit = 'command failed: exit code 133';

    restoreToTheEnd();

    expect($guest->disks()['scsi2'])->toBe('local-lvm:vm-100-disk-1,size=10G')
        ->and($guest->firewall['rules'])->toHaveCount(1)
        ->and($added->fresh()->interface)->toBe('scsi2')
        ->and($this->server->lifecycle)->toBe(ServerLifecycle::READY)
        ->and($this->server->deployments()->sole()->status)->toBe(DeploymentStatus::FAILED);

    Queue::assertNotPushed(ApplyRestoredSettingsJob::class);
});

describe('reading a backup\'s config', function (): void {
    it('lists only the disks the archive holds, with the storage they came from', function (): void {
        $contents = BackupContents::fromConfig(<<<'CONFIG'
            #a note
            boot: order=ide2;virtio0
            efidisk0: local-lvm:vm-100-disk-3,size=4M
            ide0: local-lvm:vm-100-cloudinit,media=cdrom,size=4M
            ide2: none,media=cdrom
            scsi1: local-lvm:vm-100-disk-1,backup=0,size=8G
            sata1: /dev/sdb,size=100G
            virtio0: local:100/vm-100-disk-0.qcow2,discard=on,size=2252M
            #qmdump#map:efidisk0:drive-efidisk0:local-lvm:raw:
            #qmdump#map:virtio0:drive-virtio0:local:qcow2:
            [snapshot]
            scsi5: local-lvm:vm-100-disk-9,size=1G
            CONFIG);

        expect($contents->disks)->toBe([
            'virtio0' => ['storage' => 'local', 'volume' => 'local:100/vm-100-disk-0.qcow2', 'size' => 2252 * 1024 ** 2],
        ])->and($contents->bootSlot)->toBe('virtio0');
    });
});
