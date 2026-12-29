<?php

use App\Enums\Audit\AuditEvent;
use App\Enums\Server\PowerCommand;
use App\Enums\Server\ServerLifecycle;
use App\Enums\Server\ServerPermission;
use App\Jobs\Server\MountCopiedISOJob;
use App\Models\AuditLog;
use App\Models\ISO;
use App\Models\Storage;
use App\Models\User;
use App\Services\ISOs\PendingMounts;
use App\Services\Servers\Power\ServerPowerLockService;
use App\Support\Outbound\RedirectFollower;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;

const DEBIAN = 'local:iso/debian-13.iso';

/**
 * A node that answers for one VM: its drives as `/pending` lists them, the ISOs on its storage and
 * how its tasks ended. A write to a drive the VM has takes effect at once, one to another waits.
 */
function fakeDrives(array $rows = [], array $files = ['debian-13.iso'], int $size = 700 * 1048576, ?string $task = 'OK'): object
{
    $node = (object) [
        'rows' => $rows, 'files' => $files, 'size' => $size, 'task' => $task, 'writes' => [],
        'power' => 'running', 'qemu' => null, 'commands' => [], 'log' => [],
    ];

    Http::fake([
        '*/pending' => fn () => Http::response(['data' => collect($node->rows)
            ->map(fn (array $row, string $key) => ['key' => $key, ...$row])->values()->all()]),
        '*/config' => function ($request) use ($node) {
            if ($request->method() === 'GET') {
                $config = Arr::except(serverConfigFixture()['data'], ['ide2', 'ide0', 'scsi0']);

                return Http::response(['data' => [
                    ...$config,
                    'digest' => 'abc',
                    ...collect($node->rows)->map(fn (array $row) => $row['pending'] ?? $row['value'])->all(),
                ]]);
            }

            $write = $request->data();
            $node->writes[] = $write;

            foreach ($write as $key => $value) {
                if ($key === 'delete') {
                    unset($node->rows[$value]);
                } elseif ($key !== 'digest') {
                    $node->rows[$key] = isset($node->rows[$key]) ? ['value' => $value] : ['pending' => $value];
                }
            }

            return Http::response(['data' => null]);
        },
        '*/storage/*/content*' => fn ($request) => Http::response(['data' => $request->method() === 'DELETE' ? null
            : array_map(fn (string $file) => ['volid' => "local:iso/$file", 'size' => $node->size], $node->files)]),
        '*/status/current' => fn () => Http::response(['data' => [
            'status' => $node->power, 'qmpstatus' => $node->qemu ?? $node->power, 'cpu' => 0, 'maxmem' => 1024, 'mem' => 0, 'uptime' => 60,
        ]]),
        '*/status/*' => function ($request) use ($node) {
            if ($request->method() !== 'POST') {
                return null;
            }

            $node->commands[] = basename($request->url());

            return Http::response(['data' => 'UPID:power']);
        },
        '*/download-url' => Http::response(['data' => 'UPID:download']),
        '*/tasks/*/log*' => fn () => Http::response(['data' => array_map(fn (string $line) => ['n' => 1, 't' => $line], $node->log)]),
        '*/tasks/*/status' => fn () => Http::response(['data' => [
            'upid' => 'UPID:download', 'type' => 'download', 'id' => '', 'user' => 'root@pam', 'node' => 'pve',
            'pid' => 1, 'pstart' => 1, 'starttime' => 1,
            'status' => $node->task === null ? 'running' : 'stopped',
            ...($node->task === null ? [] : ['exitstatus' => $node->task]),
        ]]),
    ]);

    return $node;
}

beforeEach(function (): void {
    Cache::flush();
    Queue::fake();
    [$this->owner, $this->node, $this->server] = createServerModel();
    $this->node->storages()->update(['pve_content' => 'images']);
    $this->node->storages()->attach(Storage::factory()->create(['name' => 'local', 'pve_content' => 'images,iso']));
    $this->iso = ISO::factory()->create(['name' => 'Debian 13', 'file_name' => 'debian-13.iso', 'size' => 700 * 1048576, 'is_admin_only' => false]);
    $this->base = "/api/client/v1/servers/{$this->server->uuid}/settings/hardware";
    $this->actingAs($this->owner);

    $this->runCopyJob = fn () => app()->call([
        (new MountCopiedISOJob($this->server, $this->iso, $this->node->id, 'UPID:download'))->withFakeQueueInteractions(),
        'handle',
    ]);
});

it('says when an ISO waits for a restart, because the running server has no drive for it', function (): void {
    $node = fakeDrives(['scsi0' => ['value' => 'local-lvm:vm-1-disk-0,size=8G'], 'ide0' => ['value' => 'local-lvm:vm-1-cloudinit,media=cdrom']]);

    $this->postJson("{$this->base}/isos/{$this->iso->uuid}/mount")->assertOk()->assertJsonPath('data.state', 'at_restart');

    expect($node->writes)->toBe([['ide1' => DEBIAN.',media=cdrom', 'digest' => 'abc']]);
    $this->getJson("{$this->base}/isos")->assertJsonPath('data.0.state', 'at_restart')->assertJsonPath('data.0.mounted', true);
    $this->getJson("{$this->base}/media")
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.drive', 'ide1')
        ->assertJsonPath('data.0.state', 'at_restart');
});

it('empties the drive when it ejects, and mounts the next ISO in there', function (): void {
    $node = fakeDrives(['ide2' => ['value' => DEBIAN.',media=cdrom,size=700M']]);

    $this->deleteJson("{$this->base}/media/ide2")->assertNoContent();
    expect($node->writes)->toBe([['ide2' => 'none,media=cdrom']]);
    $this->getJson("{$this->base}/media")->assertJsonCount(0, 'data');

    $this->postJson("{$this->base}/isos/{$this->iso->uuid}/mount")->assertOk()->assertJsonPath('data.state', 'mounted');
    expect($node->writes[1])->toBe(['ide2' => DEBIAN.',media=cdrom', 'digest' => 'abc']);

    $this->postJson("{$this->base}/isos/{$this->iso->uuid}/mount")->assertConflict()->assertJsonPath('code', 'iso_already_mounted');
    $this->postJson("{$this->base}/isos/{$this->iso->uuid}/unmount")->assertNoContent();
    $this->postJson("{$this->base}/isos/{$this->iso->uuid}/unmount")->assertConflict()->assertJsonPath('code', 'iso_already_unmounted');
});

describe('mount and restart', function (): void {
    beforeEach(function (): void {
        Sleep::fake();
        $this->mount = fn (array $payload = ['restart' => true]) => $this->postJson("{$this->base}/isos/{$this->iso->uuid}/mount", $payload);
        $this->disk = ['scsi0' => ['value' => 'local-lvm:vm-1-disk-0,size=8G']];
    });

    it('starts the server from the ISO until that is ejected', function (string $power, string $command): void {
        $node = fakeDrives([...$this->disk, 'ide2' => ['value' => 'none,media=cdrom'], 'boot' => ['value' => 'order=scsi0;net0;ide2']]);
        $node->power = $power;

        ($this->mount)()->assertOk()->assertJsonPath('data.state', 'mounted');

        expect($node->writes)->toBe([
            ['ide2' => DEBIAN.',media=cdrom', 'digest' => 'abc'],
            ['boot' => 'order=ide2;scsi0;net0'],
        ])->and($node->commands)->toBe([$command])
            ->and(AuditLog::query()->pluck('event')->all())->toBe([AuditEvent::SERVER_POWER_SENT, AuditEvent::SERVER_MEDIA_MOUNTED]);

        $this->postJson("{$this->base}/isos/{$this->iso->uuid}/unmount")->assertNoContent();

        expect(array_slice($node->writes, 2))->toBe([['boot' => 'order=scsi0;net0;ide2'], ['ide2' => 'none,media=cdrom']]);
    })->with([
        'a running one' => ['running', 'reboot'],
        'one that is off' => ['stopped', 'start'],
    ]);

    it('starts from the ISO when the server has no boot order', function (): void {
        $node = fakeDrives([...$this->disk, 'boot' => ['value' => 'legacy=c']]);

        ($this->mount)()->assertOk();

        expect($node->writes[1])->toBe(['boot' => 'order=ide0;sata0;scsi0']);
    });

    it('only mounts the ISO without it', function (): void {
        $node = fakeDrives([...$this->disk, 'boot' => ['value' => 'order=scsi0']]);

        ($this->mount)([])->assertOk();

        expect($node->writes)->toHaveCount(1)->and($node->commands)->toBe([]);
    });

    it('restarts from an ISO that is already mounted', function (): void {
        $node = fakeDrives([...$this->disk, 'ide2' => ['value' => DEBIAN.',media=cdrom'], 'boot' => ['value' => 'order=scsi0;ide2']]);

        ($this->mount)()->assertOk();

        expect($node->writes)->toBe([['boot' => 'order=ide2;scsi0']])->and($node->commands)->toBe(['reboot']);
    });

    it('takes a drive the server never got out of the boot order', function (): void {
        $node = fakeDrives([...$this->disk, 'ide0' => ['pending' => DEBIAN.',media=cdrom'], 'boot' => ['value' => 'order=ide0;scsi0']]);

        $this->deleteJson("{$this->base}/media/ide0")->assertNoContent();

        expect($node->writes)->toBe([['boot' => 'order=scsi0'], ['delete' => 'ide0']]);
    });

    it('waits for the node to copy the ISO, and for another power action to end', function (): void {
        $node = fakeDrives([...$this->disk, 'boot' => ['value' => 'order=scsi0']], files: [], task: null);

        ($this->mount)()->assertAccepted()->assertJsonPath('data.state', 'copying');
        $this->getJson("{$this->base}/isos")->assertJsonPath('data.0.is_restart_pending', true);

        $node->files = ['debian-13.iso'];
        $node->task = 'OK';
        app(ServerPowerLockService::class)->acquire($this->server, PowerCommand::SHUTDOWN);
        ($this->runCopyJob)();
        expect($node->commands)->toBe([]);

        Cache::forget(app(ServerPowerLockService::class)->key($this->server));
        ($this->runCopyJob)();

        expect($node->commands)->toBe(['reboot'])
            ->and($node->rows['boot'])->toBe(['value' => 'order=ide0;scsi0']);
        $this->getJson("{$this->base}/isos")->assertJsonPath('data.0.is_restart_pending', false)->assertJsonPath('data.0.mounted', true);
    });

    it('mounts nothing while another power action runs', function (): void {
        $node = fakeDrives($this->disk);
        app(ServerPowerLockService::class)->acquire($this->server, PowerCommand::SHUTDOWN);

        ($this->mount)()->assertConflict();

        expect($node->writes)->toBe([]);
    });

    it('changes nothing for a paused server, and says so', function (): void {
        $node = fakeDrives([...$this->disk, 'boot' => ['value' => 'order=scsi0']], files: [], task: null);
        $node->qemu = 'io-error';
        ($this->mount)()->assertAccepted();

        // Once the node has downloaded the ISO.
        $node->files = ['debian-13.iso'];
        $node->task = 'OK';
        ($this->runCopyJob)();

        foreach ([admin(), $this->owner] as $viewer) {
            $this->actingAs($viewer)->getJson("{$this->base}/isos")
                ->assertJsonPath('data.0.state', 'failed')
                ->assertJsonPath('data.0.error', 'The server is paused. Resume it, or force it off.');
        }

        ($this->mount)()->assertConflict()->assertJsonPath('code', 'server_paused');

        expect($node->writes)->toBe([])->and($node->commands)->toBe([]);
    });

    it('takes the permission to restart and to start', function (array $permissions, int $status): void {
        fakeDrives($this->disk);
        $this->actingAs(subuser($this->server, [ServerPermission::SETTINGS_MEDIA, ...$permissions]));

        ($this->mount)()->assertStatus($status);
    })->with([
        [[], 403],
        [[ServerPermission::POWER_RESTART], 403],
        [[ServerPermission::POWER_RESTART, ServerPermission::POWER_START], 200],
    ]);
});

it('names a mounted ISO on the Storage page as the library does', function (): void {
    fakeDrives(['ide0' => ['value' => 'local:iso/gone.iso,media=cdrom,size=68M'], 'ide2' => ['value' => DEBIAN.',media=cdrom']]);

    $devices = collect($this->getJson("{$this->base}/storage")->assertOk()->json('data.devices'))->keyBy('interface');

    expect($devices['ide0']['media_name'])->toBe('gone.iso')
        ->and($devices['ide2']['media_name'])->toBe('Debian 13');
});

it('takes back a drive the server never got', function (): void {
    $node = fakeDrives(['ide2' => ['pending' => DEBIAN.',media=cdrom']]);

    $this->deleteJson("{$this->base}/media/ide2")->assertNoContent();

    expect($node->writes)->toBe([['delete' => 'ide2']]);
});

it('names the node without a storage for ISOs only to staff', function (): void {
    fakeDrives();
    $this->node->storages()->update(['pve_content' => 'images']);
    $mount = fn (User $user) => $this->actingAs($user)->postJson("{$this->base}/isos/{$this->iso->uuid}/mount")
        ->assertConflict()
        ->assertJsonPath('code', 'no_iso_storage')
        ->json('message');

    expect($mount($this->owner))->toBe("The server's node has no storage for ISOs.")
        ->and($mount(admin()))->toBe("No storage on {$this->node->name} accepts ISOs.");
});

it('has no node fetch a link that leads somewhere private', function (): void {
    fakeDrives(files: []);
    fakeDns(['mirror.internal' => ['10.0.0.5']]);
    app()->forgetInstance(RedirectFollower::class);
    $this->iso->update(['url' => 'http://mirror.internal/debian-13.iso']);
    $mount = fn (User $user) => $this->actingAs($user)->postJson("{$this->base}/isos/{$this->iso->uuid}/mount")
        ->assertConflict()
        ->assertJsonPath('code', 'iso_link_refused')
        ->json('message');

    expect($mount($this->owner))->toBe("This ISO can't be copied to the server's node.")
        ->and($mount(admin()))->toStartWith("The ISO's link can't be used: mirror.internal isn't a public address.")
        ->and(Http::recorded(fn ($request) => str_contains($request->url(), 'download-url') || str_contains($request->url(), 'mirror')))->toBeEmpty();
    $this->getJson("{$this->base}/isos")->assertJsonPath('data.0.state', null);
});

it('lists every mounted ISO, also one that left the library', function (): void {
    fakeDrives([
        'ide0' => ['value' => 'local:iso/gone.iso,media=cdrom,size=68M'],
        'ide1' => ['value' => 'none,media=cdrom'],
        // Unmounted by an earlier version while the server ran: it still has it.
        'ide2' => ['value' => DEBIAN.',media=cdrom', 'delete' => 1],
    ]);

    $this->getJson("{$this->base}/media")->assertJsonPath('data', [
        ['drive' => 'ide0', 'name' => 'gone.iso', 'size' => 68 * 1048576, 'state' => 'mounted'],
        ['drive' => 'ide2', 'name' => 'Debian 13', 'size' => 0, 'state' => 'mounted'],
    ]);
    $this->deleteJson("{$this->base}/media/ide1")->assertConflict()->assertJsonPath('code', 'iso_already_unmounted');
});

it('copies an ISO to the node first, and mounts it when that is done', function (): void {
    $node = fakeDrives(files: [], task: null);

    $this->postJson("{$this->base}/isos/{$this->iso->uuid}/mount")->assertAccepted()->assertJsonPath('data.state', 'copying');
    // A second press waits for the same copy.
    $this->postJson("{$this->base}/isos/{$this->iso->uuid}/mount")->assertAccepted()->assertJsonPath('data.state', 'copying');
    $this->getJson("{$this->base}/isos")->assertJsonPath('data.0.state', 'copying')->assertJsonPath('data.0.mounted', false);
    Queue::assertPushedTimes(MountCopiedISOJob::class, 1);

    ($this->runCopyJob)();
    expect($node->writes)->toBe([]);

    $node->files = ['debian-13.iso'];
    $node->task = 'OK';
    ($this->runCopyJob)();

    expect($node->writes)->toBe([['ide0' => DEBIAN.',media=cdrom', 'digest' => 'abc']]);
    $this->getJson("{$this->base}/isos")->assertJsonPath('data.0.state', 'at_restart');
});

it('waits with the ISO while something else is done to the server', function (ServerLifecycle $busy): void {
    $node = fakeDrives(files: [], task: null);
    $this->postJson("{$this->base}/isos/{$this->iso->uuid}/mount", ['restart' => true])->assertAccepted();
    $node->files = ['debian-13.iso'];
    $node->task = 'OK';
    $this->server->update(['lifecycle' => $busy]);

    ($this->runCopyJob)();

    expect($node->writes)->toBe([])
        ->and($node->commands)->toBe([])
        ->and(app(PendingMounts::class)->isWaiting($this->server, $this->iso))->toBeTrue();

    $this->server->update(['lifecycle' => ServerLifecycle::READY]);
    ($this->runCopyJob)();

    expect($node->commands)->toBe(['reboot'])
        ->and(app(PendingMounts::class)->isWaiting($this->server, $this->iso))->toBeFalse();
})->with([ServerLifecycle::MIGRATING, ServerLifecycle::RESTORING_BACKUP, ServerLifecycle::INSTALLING]);

it('has the node copy an ISO once for two servers', function (): void {
    fakeDrives(files: [], task: null);
    [, , $other] = createServerModel();
    $other->update(['node_id' => $this->node->id, 'user_id' => $this->owner->id]);

    $this->postJson("{$this->base}/isos/{$this->iso->uuid}/mount")->assertAccepted();
    $this->postJson("/api/client/v1/servers/{$other->uuid}/settings/hardware/isos/{$this->iso->uuid}/mount")
        ->assertJsonPath('data.state', 'copying');

    Queue::assertPushedTimes(MountCopiedISOJob::class, 2);
    expect(Http::recorded(fn ($request) => str_contains($request->url(), 'download-url')))->toHaveCount(1);
});

it('says why the copy failed, the details only to an administrator', function (array $files, string $task, array $log, string $reason, ?string $path = null): void {
    $node = fakeDrives(files: [], task: null);
    $this->iso->update(['path' => $path, ...($path === null ? [] : ['url' => null])]);
    $this->postJson("{$this->base}/isos/{$this->iso->uuid}/mount")->assertAccepted();
    $node->files = $files;
    $node->size = 2048;
    $node->task = $task;
    $node->log = $log;

    ($this->runCopyJob)();

    expect($node->writes)->toBe([])
        ->and(Http::recorded(fn ($request) => $request->method() === 'DELETE'))->toHaveCount(count($files));
    $this->getJson("{$this->base}/isos")->assertJsonPath('data.0.state', 'failed')->assertJsonPath('data.0.error', null);
    $this->actingAs(User::factory()->create(['is_root_admin' => true]))
        ->getJson("{$this->base}/isos")->assertJsonPath('data.0.error', $reason);
})->with([
    'the task failed' => [[], 'storage is full', [], 'storage is full'],
    'it saved something else' => [['debian-13.iso'], 'OK', [], 'The download was no ISO. Its link may have expired.'],
    'it saved a web page' => [['debian-13.iso'], 'OK', ['Length: unspecified [text/html]'], 'Got a web page instead of the file.'],
    'the panel sent a web page' => [[], 'checksum mismatch: got \'a\' != expect \'b\'', [
        'HTTP request sent, awaiting response... 302 Found',
        'Length: 0 [application/octet-stream]',
        'HTTP request sent, awaiting response... 200 OK',
        'Length: 2954 (2.9K) [text/html]',
        "Saving to: '/var/lib/vz/template/iso/debian-13.iso.tmp'",
    ], 'Got a web page of 2,954 bytes instead of the file.', 'iso/a.iso'],
    'a proxy cut the file off' => [[], 'checksum mismatch: got \'a\' != expect \'b\'', ['Length: 104857600 (100M) [application/x-iso9660-image]'],
        'Got 104,857,600 bytes, but the file has 734,003,200.', 'iso/a.iso'],
    'the server refused' => [[], 'download failed: exit code 8', ['2026-12-24 09:12:01 ERROR 403: Forbidden.'], 'Got an error instead of the file: 403 Forbidden.', 'iso/a.iso'],
    'only the content differs' => [[], 'checksum mismatch: got \'a\' != expect \'b\'', ['Length: 734003200 (700M) [application/octet-stream]'],
        'checksum mismatch: got \'a\' != expect \'b\'', 'iso/a.iso'],
]);

it('gives up on a copy that is canceled', function (): void {
    $node = fakeDrives(files: [], task: null);
    $this->postJson("{$this->base}/isos/{$this->iso->uuid}/mount")->assertAccepted();

    $this->postJson("{$this->base}/isos/{$this->iso->uuid}/unmount")->assertNoContent();
    $node->files = ['debian-13.iso'];
    $node->task = 'OK';
    ($this->runCopyJob)();

    expect($node->writes)->toBe([])
        ->and(app(PendingMounts::class)->find($this->server, $this->iso))->toBeNull();
});

it('says so when the config changed while it mounted', function (): void {
    Http::fake(['*/config' => Http::sequence()
        ->push(serverConfigFixture())
        ->push(['data' => null, 'errors' => ['detected modified configuration - file changed by other user? Try again.']], 500)]);
    fakeDrives();

    $this->postJson("{$this->base}/isos/{$this->iso->uuid}/mount")->assertStatus(409);
});
