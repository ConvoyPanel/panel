<?php

use App\Enums\Audit\AuditEvent;
use App\Enums\Server\DeploymentStatus;
use App\Enums\Server\DeploymentType;
use App\Enums\Server\ServerLifecycle;
use App\Enums\Server\ServerPermission;
use App\Jobs\Middleware\StopWithRebuild;
use App\Jobs\Server\ConfigureVmJob;
use App\Jobs\Server\FetchImageJob;
use App\Jobs\Server\ReplaceImageJob;
use App\Jobs\Server\StopVmJob;
use App\Jobs\Server\UpdateSshKeysJob;
use App\Models\AuditLog;
use App\Models\Provisioner;
use App\Models\User;
use App\Services\Servers\VmSyncService;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

const KEPT_KEY = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIIJTHJoJD0NjZ8J0bHbM7R6n0m2ZxW6k3uT2dNn1Y5pq me@laptop';

/** The jobs of the one chain that was dispatched, in order. */
function chainedJobs(): Collection
{
    return collect(Queue::pushedJobs())
        ->flatten(1)
        ->map(fn (array $pushed) => $pushed['job'])
        ->filter(fn (object $job) => ($job->chained ?? []) !== [])
        ->flatMap(fn (object $job) => [$job, ...array_map(unserialize(...), $job->chained)]);
}

/** @param array<string, mixed> $body */
function rebuild(User $user, string $uuid, array $body = []): void
{
    test()->actingAs($user)
        ->withSession(confirmedSession())
        ->postJson("/api/client/v1/servers/{$uuid}/settings/reinstall", [
            'image_uuid' => installableImage()->uuid,
            'account_password' => 'Correct-Horse-9!',
            'should_start_on_completion' => true,
            ...$body,
        ])
        ->assertAccepted();
}

beforeEach(function (): void {
    [$this->user, , $this->server] = createServerModel();
    fakeProxmox(['*/firewall/ipset*' => Http::response(['data' => []]), '*/config' => Http::response(serverConfigFixture([
        'sshkeys' => rawurlencode(KEPT_KEY),
        'nameserver' => '9.9.9.9 149.112.112.112',
    ]))]);
});

it('keeps the SSH keys and nameservers of the guest it replaces', function (): void {
    rebuild($this->user, $this->server->uuid);

    $jobs = chainedJobs();

    expect($jobs->firstWhere(fn (object $job) => $job instanceof UpdateSshKeysJob)?->keys)->toBe(KEPT_KEY)
        ->and($jobs->firstWhere(fn (object $job) => $job instanceof ConfigureVmJob)->nameservers)
        ->toBe(['9.9.9.9', '149.112.112.112']);
});

it('hands the kept SSH keys to another try when the rebuild fails', function (): void {
    rebuild($this->user, $this->server->uuid);

    $this->server->deployments()->sole()->fail(ServerLifecycle::INSTALL_FAILED);

    $this->getJson("/api/client/v1/servers/{$this->server->uuid}/deployment")
        ->assertOk()
        ->assertJsonPath('data.settings.ssh_keys', [KEPT_KEY]);
});

it('clears the SSH keys when it is sent an empty list', function (): void {
    rebuild($this->user, $this->server->uuid, ['ssh_keys' => []]);

    expect(chainedJobs()->contains(fn (object $job) => $job instanceof UpdateSshKeysJob))->toBeFalse();
});

it('needs no password while there are keys to keep', function (): void {
    rebuild($this->user, $this->server->uuid, ['account_password' => null]);

    expect(chainedJobs()->firstWhere(fn (object $job) => $job instanceof UpdateSshKeysJob)?->keys)->toBe(KEPT_KEY);
});

it('refuses to install a server nobody could sign in to', function (string $guestKeys, array $body, bool $isWindows): void {
    Http::swap(new Factory);
    fakeProxmox(['*/config' => Http::response(serverConfigFixture(['sshkeys' => rawurlencode($guestKeys)]))]);
    $image = installableImage();
    $image->update(['ostype' => $isWindows ? 'win11' : 'l26']);

    $this->actingAs($this->user)->withSession(confirmedSession())
        ->postJson("/api/client/v1/servers/{$this->server->uuid}/settings/reinstall", [
            'image_uuid' => $image->uuid, 'should_start_on_completion' => true, ...$body,
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrorFor('account_password');

    expect($this->server->deployments()->count())->toBe(0)
        ->and($this->server->fresh()->lifecycle)->toBe(ServerLifecycle::READY);
})->with([
    'no keys to keep' => ['', [], false],
    'keys cleared' => [KEPT_KEY, ['ssh_keys' => []], false],
    'Windows, which the keys do not open' => [KEPT_KEY, [], true],
]);

it('has nothing to keep on a server that was never installed', function (): void {
    $this->server->forceFill(['smbios_uuid' => null, 'lifecycle' => ServerLifecycle::DEFERRED_OS_SELECTION])->save();

    rebuild($this->user, $this->server->uuid);

    Http::assertNotSent(fn (Request $request) => str_ends_with($request->url(), '/config'));
});

it('gives the new guest the nameservers it was handed rather than the node\'s', function (): void {
    $this->server->node->update(['nameservers' => ['1.1.1.1']]);

    app(VmSyncService::class)->handle($this->server->refresh(), freshGuest: true, nameservers: ['9.9.9.9']);

    Http::assertSent(fn (Request $request) => $request->method() === 'PUT'
        && ($request->data()['nameserver'] ?? null) === '9.9.9.9');
});

/** @return list<string> */
function chainedNames(): array
{
    return chainedJobs()->map(fn (object $job) => class_basename($job))->all();
}

it('downloads the image before it touches the old server', function (): void {
    $this->server->forceFill(['host_keys' => [['type' => 'ed25519']]])->save();
    $old = $this->server->image_definition_id;

    rebuild($this->user, $this->server->uuid);

    expect(chainedNames())->toBe([
        'FetchImageJob', 'StopVmJob', 'DeleteVmJob', 'ReplaceImageJob', 'ImportVmJob', 'ConfigureVmJob',
        'UpdatePasswordJob', 'UpdateSshKeysJob', 'SendPowerCommandJob', 'CompleteDeploymentJob',
    ])
        ->and($this->server->deployments()->sole())
        ->type->toBe(DeploymentType::REINSTALL)
        // Set by the request, not by a job that can get lost.
        ->status->toBe(DeploymentStatus::RUNNING)
        // It still runs its old system.
        ->and($this->server->fresh())
        ->image_definition_id->toBe($old)
        ->host_keys->not->toBeNull();

    $deployment = $this->server->deployments()->sole();
    app()->call([new ReplaceImageJob($deployment), 'handle']);

    expect($this->server->fresh())
        ->image_definition_id->toBe($deployment->image_definition_id)
        ->host_keys->toBeNull();
});

it('leaves the server as it was when the rebuild fails before the old one is deleted', function (string $step, ServerLifecycle $lifecycle): void {
    rebuild($this->user, $this->server->uuid);

    $deployment = $this->server->deployments()->sole();
    $deployment->steps()->where('name', $step)->sole()->markRunning();
    $deployment->fail();

    expect($this->server->fresh()->lifecycle)->toBe($lifecycle)
        ->and($deployment->fresh()->status)->toBe(DeploymentStatus::FAILED);
})->with([
    'downloading' => ['fetch-image', ServerLifecycle::READY],
    'stopping' => ['stop-vm', ServerLifecycle::READY],
    'deleting' => ['delete-vm', ServerLifecycle::INSTALL_FAILED],
]);

it('stops and deletes nothing on a first install', function (): void {
    $this->server->forceFill(['smbios_uuid' => null, 'lifecycle' => ServerLifecycle::DEFERRED_OS_SELECTION])->save();

    rebuild($this->user, $this->server->uuid);

    $deployment = $this->server->deployments()->sole();

    expect(chainedNames())->toContain('ImportVmJob')->not->toContain('StopVmJob')->not->toContain('DeleteVmJob')
        ->and($deployment->type)->toBe(DeploymentType::INSTALL)
        ->and($deployment->steps()->pluck('name')->first())->toBe('fetch-image')
        ->and($this->server->fresh()->image_definition_id)->toBe($deployment->image_definition_id);

    // Its download fails, and it is tried again from the page that says so.
    $deployment->fail();
    expect($this->server->fresh()->lifecycle)->toBe(ServerLifecycle::INSTALL_FAILED);

    rebuild($this->user, $this->server->uuid);

    expect($this->server->deployments()->latest('id')->first()->steps()->pluck('name'))->not->toContain('delete-vm');
});

it('clears away what a failed install left', function (): void {
    $this->server->forceFill(['smbios_uuid' => null, 'lifecycle' => ServerLifecycle::DEFERRED_OS_SELECTION])->save();
    rebuild($this->user, $this->server->uuid);

    $deployment = $this->server->deployments()->sole();
    $deployment->steps()->where('name', 'import')->sole()->markRunning();
    $this->server->forceFill(['smbios_uuid' => FIXTURE_GUEST_UUID])->save();
    $deployment->fail();

    rebuild($this->user, $this->server->uuid);

    expect($this->server->deployments()->latest('id')->first()->steps()->pluck('name'))->toContain('delete-vm');
});

it('says what a node lacks for an image only to staff', function (): void {
    $image = installableImage();
    $this->server->node->storages()->update(['pve_content' => 'images']);
    $refusal = fn (User $user) => $this->actingAs($user)->withSession(confirmedSession())
        ->postJson("/api/client/v1/servers/{$this->server->uuid}/settings/reinstall", [
            'image_uuid' => $image->uuid, 'account_password' => 'Correct-Horse-9!', 'should_start_on_completion' => true,
        ])
        ->assertUnprocessable()
        ->json('errors.image_uuid');

    expect($refusal($this->user))->toBe(["The server's node can't install this image right now."])
        ->and($refusal(admin())[0])->toStartWith("No storage on {$this->server->node->name} accepts disk images.");

    $this->server->node->storages()->update(['pve_content' => 'images,import,snippets']);
    $image->provisioners()->attach(Provisioner::create(['name' => 'Panel', 'script' => 'runcmd: []', 'fields' => []]), ['position' => 0]);
    $this->server->node->update(['agent_capabilities' => []]);

    expect($refusal($this->user))->toBe(["The server's node can't install this image right now."])
        ->and($refusal(admin())[0])->toContain($this->server->node->name);
});

it('refuses a second install while the first one runs', function (): void {
    $this->server->update(['lifecycle' => ServerLifecycle::DEFERRED_OS_SELECTION]);
    rebuild($this->user, $this->server->uuid);
    $name = $this->server->deployments()->sole()->imageDefinition->name;

    $this->actingAs($this->user)
        ->postJson("/api/client/v1/servers/{$this->server->uuid}/settings/reinstall", [
            'image_uuid' => installableImage()->uuid,
            'account_password' => 'Correct-Horse-9!',
            'should_start_on_completion' => true,
        ])
        ->assertConflict()
        ->assertJsonPath('code', 'server_busy')
        ->assertJsonPath('message', "{$name} is already being installed on this server.");

    expect($this->server->deployments()->count())->toBe(1);
});

it('refuses to rebuild a server whose node is away', function (): void {
    $this->server->node->update(['cluster_id' => null]);
    fakeProxmox(['*' => Http::failedConnection()]);

    $this->actingAs($this->user)->withSession(confirmedSession())
        ->postJson("/api/client/v1/servers/{$this->server->uuid}/settings/reinstall", [
            'image_uuid' => installableImage()->uuid,
            'account_password' => 'Correct-Horse-9!',
            'should_start_on_completion' => true,
        ])
        ->assertServerError();

    expect($this->server->fresh()->lifecycle)->toBe(ServerLifecycle::READY)
        ->and($this->server->deployments()->count())->toBe(0);
});

it('lists every disk it erases, before and in its answer', function (string $url, bool $isStaff): void {
    Http::swap(new Factory);
    fakeProxmox(['*/config' => Http::response(['data' => ['digest' => 'abc', 'boot' => 'order=scsi1', 'smbios1' => 'uuid='.FIXTURE_GUEST_UUID,
        'ide2' => 'local:iso/debian.iso,media=cdrom,size=600M',
        'scsi3' => 'local-lvm:vm-100-cloudinit,media=cdrom,size=4M',
        // Added in Proxmox, so the panel has no record of it.
        'scsi0' => 'local-lvm:vm-100-disk-1,size=20G',
        'scsi1' => 'local-lvm:vm-100-disk-0,size=10G',
    ]])]);
    $url = sprintf($url, $this->server->uuid);
    $disks = [
        ['size' => 10 * 1024 ** 3, 'is_primary' => true],
        ['size' => 20 * 1024 ** 3, 'is_primary' => false],
    ];
    $this->actingAs($isStaff ? admin() : $this->user)->withSession(confirmedSession());

    $this->getJson("{$url}/settings/reinstall")->assertOk()->assertExactJson(['data' => ['erased_disks' => $disks]]);

    $this->postJson("{$url}/settings/reinstall", ['image_uuid' => installableImage()->uuid, 'should_start_on_completion' => true, 'account_password' => 'Str0ng!Passw0rd'])
        ->assertAccepted()
        ->assertExactJson(['data' => ['erased_disks' => $disks]]);
})->with([
    'customer' => ['/api/client/v1/servers/%s', false],
    'admin' => ['/api/admin/servers/%s', true],
]);

it('lists the disks on record while the node does not answer', function (): void {
    Http::swap(new Factory);
    Http::fake(['*' => Http::response('', 595)]);
    $this->server->disks()->createMany([
        ['storage_id' => $this->server->storage_id, 'size' => 20 * 1024 ** 3, 'interface' => 'scsi1', 'is_primary' => false, 'disk_index' => 1],
        ['storage_id' => $this->server->storage_id, 'size' => 10 * 1024 ** 3, 'interface' => 'scsi0', 'is_primary' => true, 'disk_index' => 0],
    ]);

    $this->actingAs($this->user)->getJson("/api/client/v1/servers/{$this->server->uuid}/settings/reinstall")
        ->assertOk()
        ->assertJsonPath('data.erased_disks.*.size', [10 * 1024 ** 3, 20 * 1024 ** 3]);
});

it('has no disks to erase on a server without a system', function (): void {
    $this->server->forceFill(['smbios_uuid' => null, 'lifecycle' => ServerLifecycle::DEFERRED_OS_SELECTION])->save();

    $this->actingAs($this->user)->getJson("/api/client/v1/servers/{$this->server->uuid}/settings/reinstall")
        ->assertOk()
        ->assertJsonPath('data.erased_disks', []);
});

it('shows what a rebuild erases only to someone who may rebuild', function (): void {
    $this->actingAs(subuser($this->server, [ServerPermission::POWER_START]))
        ->getJson("/api/client/v1/servers/{$this->server->uuid}/settings/reinstall")
        ->assertForbidden();
});

describe('canceling', function (): void {
    /** Whether the job gets past the check for a canceled rebuild. */
    function goesOn(object $job): bool
    {
        $ran = false;
        (new StopWithRebuild)->handle($job, function () use (&$ran): void {
            $ran = true;
        });

        return $ran;
    }

    beforeEach(function (): void {
        rebuild($this->user, $this->server->uuid);
        $this->deployment = $this->server->deployments()->sole();
        $this->step = fn (string $name) => $this->deployment->steps()->where('name', $name)->sole();
    });

    it('stops the download and gives the server back as it was', function (string $url, bool $isStaff): void {
        ($this->step)('fetch-image')->update(['status' => DeploymentStatus::RUNNING, 'task_upid' => 'UPID:download']);
        $fetch = new FetchImageJob(($this->step)('fetch-image'));
        $fetch->chained = ['the rest of the rebuild'];

        $this->actingAs($isStaff ? admin() : $this->user)
            ->deleteJson(sprintf($url, $this->server->uuid))
            ->assertNoContent();

        Http::assertSent(fn (Request $request) => $request->method() === 'DELETE' && str_contains($request->url(), 'tasks/UPID'));
        expect($this->server->fresh()->lifecycle)->toBe(ServerLifecycle::READY)
            ->and($this->deployment->fresh()->status)->toBe(DeploymentStatus::FAILED)
            ->and(($this->step)('fetch-image')->error_code)->toBe('canceled')
            ->and(AuditLog::query()->where('event', AuditEvent::SERVER_REINSTALL_CANCELED)->exists())->toBeTrue()
            // What is left of it in the queue does nothing.
            ->and(goesOn($fetch))->toBeFalse()
            ->and($fetch->chained)->toBe([]);
    })->with([
        'customer' => ['/api/client/v1/servers/%s/settings/reinstall', false],
        'admin' => ['/api/admin/servers/%s/settings/reinstall', true],
    ]);

    it('is over even if the node does not answer', function (): void {
        ($this->step)('fetch-image')->update(['status' => DeploymentStatus::RUNNING, 'task_upid' => 'UPID:download']);
        Http::swap(new Factory);
        fakeProxmox(['*' => Http::failedConnection()]);

        $this->deleteJson("/api/client/v1/servers/{$this->server->uuid}/settings/reinstall")->assertNoContent();

        expect($this->server->fresh()->lifecycle)->toBe(ServerLifecycle::READY);
    });

    it('is offered until the old system is being stopped, and refused after that', function (): void {
        $url = "/api/client/v1/servers/{$this->server->uuid}";
        ($this->step)('fetch-image')->markRunning();
        $this->getJson("{$url}/deployment")->assertOk()->assertJsonPath('data.is_cancelable', true);

        ($this->step)('fetch-image')->markCompleted();
        expect(goesOn(new StopVmJob(($this->step)('stop-vm'))))->toBeTrue();

        $this->getJson("{$url}/deployment")->assertOk()->assertJsonPath('data.is_cancelable', false);
        $this->deleteJson("{$url}/settings/reinstall")
            ->assertConflict()
            ->assertJsonPath('code', 'rebuild_past_cancel');
        expect($this->server->fresh()->lifecycle)->toBe(ServerLifecycle::INSTALLING);
    });

    it('leaves the next rebuild alone when a job of the canceled one fails late', function (): void {
        $this->deleteJson("/api/client/v1/servers/{$this->server->uuid}/settings/reinstall")->assertNoContent();
        rebuild($this->user, $this->server->uuid);

        $this->deployment->fresh()->fail();

        expect($this->server->fresh()->lifecycle)->toBe(ServerLifecycle::INSTALLING);
    });

    it('is refused without a rebuild, and to someone who may not rebuild', function (): void {
        $url = "/api/client/v1/servers/{$this->server->uuid}/settings/reinstall";
        $this->actingAs(subuser($this->server, [ServerPermission::POWER_START]))->deleteJson($url)->assertForbidden();

        $this->deployment->fail();

        $this->actingAs($this->user)->deleteJson($url)
            ->assertConflict()
            ->assertJsonPath('code', 'no_running_rebuild');
    });
});
