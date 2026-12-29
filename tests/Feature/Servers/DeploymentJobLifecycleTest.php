<?php

use App\Data\Server\Proxmox\Activity\TaskData;
use App\Data\Server\Proxmox\ServerStateData;
use App\Enums\Server\DeploymentStatus;
use App\Enums\Server\DeploymentType;
use App\Enums\Server\FailureCause;
use App\Enums\Server\PowerCommand;
use App\Enums\Server\PowerState;
use App\Enums\Server\ServerLifecycle;
use App\Enums\Server\VmidOwner;
use App\Exceptions\Http\Node\NoQuorumException;
use App\Exceptions\Http\Server\GuestIdentityException;
use App\Exceptions\Proxmox\RequestException;
use App\Jobs\Server\DeleteVmJob;
use App\Jobs\Server\FetchImageJob;
use App\Jobs\Server\ImportVmJob;
use App\Jobs\Server\StopVmJob;
use App\Models\Deployment;
use App\Models\ImageDefinition;
use App\Models\ImageGroup;
use App\Models\Server;
use App\Services\Images\ImageResidencyService;
use App\Services\Nodes\NodeQuorumService;
use App\Services\Proxmox\ProxmoxTaskWatcher;
use App\Services\Proxmox\Server\ProxmoxActivityClient;
use App\Services\Proxmox\Server\ProxmoxPowerClient;
use App\Services\Proxmox\Server\ProxmoxServerClient;
use App\Services\Servers\GuestIdentityService;
use App\Services\Servers\MigrationLeftoverService;
use App\Services\Servers\Power\ServerPowerLockService;
use App\Services\Servers\ServerBuildService;
use App\Services\Servers\VmidAllocator;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * These jobs each own a step whose work spans many queue invocations: they kick
 * off a Proxmox task once, then re-run (release) polling it to completion. The
 * risk the merge introduces — re-issuing the command on a released run — is what
 * these tests pin down: `build`/`send`/`delete` must be called exactly once
 * across both handle() calls, guarded by the persisted task_upid.
 */
function makeStepFor(string $name): array
{
    [, , $server] = createServerModel();

    // The import job reads deployment->imageVersion; the others don't need one.
    $definitionId = null;
    $versionId = null;
    if ($name === 'import') {
        $server->update(['lifecycle' => ServerLifecycle::INSTALLING]);
        $group = ImageGroup::create(['uuid' => (string) Str::uuid(), 'name' => 'grp']);
        $definition = ImageDefinition::create([
            'image_group_id' => $group->id,
            'name' => 'img',
            'ostype' => 'l26',
        ]);
        $definitionId = $definition->id;
        $versionId = $definition->versions()->create([
            'version' => '1.0.0',
            'disks' => [[
                'slot' => 'scsi0',
                'role' => 'system',
                'url' => 'https://example.invalid/disk.qcow2',
                'path' => null,
                'sha256' => str_repeat('a', 64),
                'size' => 1024,
                'virtual_size' => 2048,
                'format' => 'qcow2',
            ]],
        ])->id;
    }

    $deployment = Deployment::create([
        'server_id' => $server->id,
        'image_definition_id' => $definitionId,
        'image_version_id' => $versionId,
        'type' => DeploymentType::INSTALL,
        'status' => DeploymentStatus::PENDING,
        'should_start_on_completion' => false,
        'requested_at' => now(),
    ]);

    return [$deployment->steps()->create(['name' => $name, 'status' => DeploymentStatus::PENDING]), $server];
}

/** A queue job stub so InteractsWithQueue::release() has something to call. */
function fakeQueueJob(): Job
{
    return Mockery::mock(Job::class)->shouldIgnoreMissing();
}

/** A Proxmox error whose body reads "does not exist", i.e. the VM is gone. */
function nonexistentVmError(): RequestException
{
    return new RequestException(
        new Response(new PsrResponse(500, [], json_encode(['message' => 'VM 100 does not exist']))),
    );
}

it('starts the import once, then resumes polling the same task to completion', function (): void {
    [$step] = makeStepFor('import');

    $service = Mockery::mock(ServerBuildService::class);
    $service->shouldReceive('build')->once()->andReturn('UPID:import:abc'); // exactly once across both runs
    $service->shouldReceive('getImportProgress')->andReturn([40, 100]);
    $service->shouldReceive('isVmCreated')->andReturn(false, true);
    $service->shouldReceive('guestAtVmid')->andReturn(VmidOwner::THIS_SERVER);

    $residency = Mockery::mock(ImageResidencyService::class);
    $residency->shouldReceive('volids')->andReturn(['system' => 'local:import/image.qcow2']);

    $job = (new ImportVmJob($step))->setJob(fakeQueueJob());

    $job->handle($service, $residency, app(VmidAllocator::class), idleTasks()); // kick + first poll: not created yet → released
    $step->refresh();
    expect($step->task_upid)->toBe('UPID:import:abc')
        ->and($step->status)->toBe(DeploymentStatus::RUNNING)
        ->and($step->progress_total)->toBe(100)
        ->and($step->progress_current)->toBe(40);

    $job->handle($service, $residency, app(VmidAllocator::class), idleTasks()); // second poll: created → completed, no rebuild
    expect($step->fresh()->status)->toBe(DeploymentStatus::COMPLETED);
});

/** The stop task, still running unless an exit status is given. */
function stopTask(?string $exitStatus = null): ProxmoxActivityClient
{
    $activity = Mockery::mock(ProxmoxActivityClient::class);
    $activity->shouldReceive('setServer')->andReturnSelf();
    $activity->shouldReceive('getStatus')->andReturn(TaskData::fromRaw(taskStatusFixture([
        'type' => 'qmshutdown',
        'status' => $exitStatus === null ? 'running' : 'stopped',
        'exitstatus' => $exitStatus,
    ])['data']));

    return $activity;
}

/** The guest running for the first read and stopped after. */
function stoppingGuest(): ProxmoxServerClient
{
    $client = Mockery::mock(ProxmoxServerClient::class);
    $client->shouldReceive('setServer')->andReturnSelf();
    $client->shouldReceive('getState')->andReturn(
        new ServerStateData(PowerState::RUNNING, 0.0, 0, 0, 0),
        new ServerStateData(PowerState::STOPPED, 0.0, 0, 0, 0),
    );

    return $client;
}

/** An identity check that finds the server's own guest, or one with the given owner. */
function ownGuest(VmidOwner $owner = VmidOwner::THIS_SERVER): GuestIdentityService
{
    $identity = Mockery::mock(GuestIdentityService::class);
    $check = $identity->shouldReceive('assertOwn');

    if ($owner !== VmidOwner::THIS_SERVER) {
        $check->andThrow(new GuestIdentityException($owner, 100));
    }

    return $identity;
}

/** A node whose cluster has quorum, or lost it. */
function quorum(bool $isPresent = true): NodeQuorumService
{
    $quorum = Mockery::mock(NodeQuorumService::class);
    $check = $quorum->shouldReceive('assertPresent');

    if (! $isPresent) {
        $check->andThrow(new NoQuorumException);
    }

    return $quorum;
}

/** Proxmox's task, still running, or ended the way given. */
function deleteTask(?string $exitStatus = null): ProxmoxTaskWatcher
{
    $tasks = Mockery::mock(ProxmoxTaskWatcher::class)->makePartial();
    $tasks->shouldReceive('finished')->andReturn($exitStatus === null
        ? null
        : TaskData::fromRaw(taskStatusFixture(['type' => 'qmdestroy', 'exitstatus' => $exitStatus])['data']));

    return $tasks;
}

it('kills the guest once, then completes when it reports stopped', function (): void {
    [$step] = makeStepFor('stop-vm');

    $power = Mockery::mock(ProxmoxPowerClient::class);
    $power->shouldReceive('setServer')->andReturnSelf();
    $power->shouldReceive('send')->once()->with(PowerCommand::KILL)->andReturn('UPID:stop'); // exactly one KILL
    $power->shouldNotReceive('shutDownOrKill');

    $client = stoppingGuest();
    $activity = stopTask();

    $job = (new StopVmJob($step))->setJob(fakeQueueJob());

    $job->handle($power, $client, $activity, ownGuest(), quorum(), app(ServerPowerLockService::class), app(MigrationLeftoverService::class)); // kill + still running → released
    expect($step->fresh()->task_upid)->toBe('UPID:stop')
        ->and($step->fresh()->status)->toBe(DeploymentStatus::RUNNING);

    $job->handle($power, $client, $activity, ownGuest(), quorum(), app(ServerPowerLockService::class), app(MigrationLeftoverService::class)); // stopped → completed
    expect($step->fresh()->status)->toBe(DeploymentStatus::COMPLETED);
});

it('shuts a graceful stop\'s guest down once, with Proxmox killing it only after the timeout', function (): void {
    [$step] = makeStepFor('stop-vm');

    $power = Mockery::mock(ProxmoxPowerClient::class);
    $power->shouldReceive('setServer')->andReturnSelf();
    $power->shouldReceive('shutDownOrKill')->once()->with(StopVmJob::SHUTDOWN_TIMEOUT)->andReturn('UPID:shutdown');
    $power->shouldNotReceive('send');

    $client = stoppingGuest();
    $activity = stopTask();

    $job = (new StopVmJob($step, graceful: true))->setJob(fakeQueueJob());

    $job->handle($power, $client, $activity, ownGuest(), quorum(), app(ServerPowerLockService::class), app(MigrationLeftoverService::class)); // shutting down → released
    expect($step->fresh()->task_upid)->toBe('UPID:shutdown')
        ->and($step->fresh()->status)->toBe(DeploymentStatus::RUNNING);

    $job->handle($power, $client, $activity, ownGuest(), quorum(), app(ServerPowerLockService::class), app(MigrationLeftoverService::class)); // stopped → completed
    expect($step->fresh()->status)->toBe(DeploymentStatus::COMPLETED);
});

it('asks Proxmox for a shutdown that ends in a kill', function (): void {
    fakeProxmox();
    [, , $server] = createServerModel();

    app(ProxmoxPowerClient::class)->setServer($server)->shutDownOrKill(StopVmJob::SHUTDOWN_TIMEOUT);

    Http::assertSent(fn (Request $request) => $request->method() === 'POST'
        && str_ends_with($request->url(), "/qemu/{$server->vmid}/status/shutdown")
        && $request->data() === ['timeout' => 120, 'forceStop' => true]);
});

it('waits past the shutdown timeout before giving up on a graceful stop', function (): void {
    [$step] = makeStepFor('stop-vm');

    // Ten minutes for a node that doesn't answer, after the shutdown.
    expect(now()->diffInSeconds((new StopVmJob($step, graceful: true))->retryUntil()))
        ->toBeGreaterThan(StopVmJob::SHUTDOWN_TIMEOUT + 600);
});

it('fails the step with Proxmox\'s reason when the stop task fails', function (ServerStateData $state): void {
    [$step] = makeStepFor('stop-vm');

    $power = Mockery::mock(ProxmoxPowerClient::class);
    $power->shouldReceive('setServer')->andReturnSelf();
    $power->shouldReceive('shutDownOrKill')->once()->andReturn('UPID:shutdown');

    $client = Mockery::mock(ProxmoxServerClient::class);
    $client->shouldReceive('setServer')->andReturnSelf();
    $client->shouldReceive('getState')->andReturn($state);

    $queueJob = Mockery::mock(Job::class)->shouldIgnoreMissing();
    $queueJob->shouldReceive('fail')->once()->with(Mockery::on(
        fn (Throwable $e) => $e->getMessage() === 'Proxmox could not stop this guest: VM is locked (backup)',
    ));
    $queueJob->shouldNotReceive('release');

    (new StopVmJob($step, graceful: true))->setJob($queueJob)
        ->handle($power, $client, stopTask('VM is locked (backup)'), ownGuest(), quorum(), app(ServerPowerLockService::class), app(MigrationLeftoverService::class));
})->with([
    'it runs' => [fn () => new ServerStateData(PowerState::RUNNING, 0.0, 0, 0, 0)],
    'a backup holds it paused' => [fn () => new ServerStateData(PowerState::STOPPED, 0.0, 0, 0, 0, isHeldPaused: true)],
]);

it('treats an already-gone guest as already stopped', function (): void {
    [$step] = makeStepFor('stop-vm');

    $power = Mockery::mock(ProxmoxPowerClient::class);
    $power->shouldReceive('setServer')->andReturnSelf();
    $power->shouldReceive('send')->andThrow(nonexistentVmError());

    $job = (new StopVmJob($step))->setJob(fakeQueueJob());
    $job->handle($power, Mockery::mock(ProxmoxServerClient::class), Mockery::mock(ProxmoxActivityClient::class), ownGuest(), quorum(), app(ServerPowerLockService::class), app(MigrationLeftoverService::class));

    expect($step->fresh()->status)->toBe(DeploymentStatus::COMPLETED);
});

it('leaves a guest that is not the server\'s alone', function (string $name, VmidOwner $owner, bool $isDone): void {
    [$step] = makeStepFor($name);

    $power = Mockery::mock(ProxmoxPowerClient::class);
    $power->shouldNotReceive('send');
    $service = Mockery::mock(ServerBuildService::class);
    $service->shouldNotReceive('delete');

    $run = $name === 'stop-vm'
        ? fn () => (new StopVmJob($step))->setJob(fakeQueueJob())
            ->handle($power, Mockery::mock(ProxmoxServerClient::class), Mockery::mock(ProxmoxActivityClient::class), ownGuest($owner), quorum(), app(ServerPowerLockService::class), app(MigrationLeftoverService::class))
        : fn () => (new DeleteVmJob($step))->setJob(fakeQueueJob())->handle($service, deleteTask(), ownGuest($owner), app(MigrationLeftoverService::class));

    // A server whose number another guest has now is deleted without it. When Convoy can't
    // tell, the step fails and says so.
    $isDone ? $run() : expect($run)->toThrow(GuestIdentityException::class);

    expect($step->fresh()->status)->toBe($isDone ? DeploymentStatus::COMPLETED : DeploymentStatus::RUNNING);
})->with(['stop-vm', 'delete-vm'])->with([
    'another guest' => [VmidOwner::ANOTHER_GUEST, true],
    'no guest' => [VmidOwner::NO_GUEST, true],
    'cannot tell' => [VmidOwner::UNKNOWN, false],
]);

it('does not stop the guest of a rebuild once its cluster has lost quorum', function (): void {
    [$step] = makeStepFor('stop-vm');
    $step->deployment->update(['type' => DeploymentType::REINSTALL]);

    $power = Mockery::mock(ProxmoxPowerClient::class);
    $power->shouldNotReceive('send');
    $job = (new StopVmJob($step))->setJob(fakeQueueJob());

    expect(fn () => $job->handle($power, Mockery::mock(ProxmoxServerClient::class), Mockery::mock(ProxmoxActivityClient::class), ownGuest(), quorum(false), app(ServerPowerLockService::class), app(MigrationLeftoverService::class)))
        ->toThrow(NoQuorumException::class);

    $job->failed(new NoQuorumException);

    expect($step->fresh()->error_code)->toBe(FailureCause::NoQuorum->value);
});

it('says why a guest was not recognized without the queue\'s message', function (): void {
    [$step] = makeStepFor('delete-vm');

    (new DeleteVmJob($step))->failed(new GuestIdentityException(VmidOwner::UNKNOWN, 100));

    expect($step->fresh())
        ->error_code->toBe(FailureCause::GuestNotRecognized->value)
        ->error_message->toContain('VMID 100');
});

it('destroys the guest once, then completes when it is gone', function (?string $exitStatus, array $isDeleted): void {
    [$step] = makeStepFor('delete-vm');

    $service = Mockery::mock(ServerBuildService::class);
    $service->shouldReceive('delete')->once()->with(Mockery::type(Server::class))->andReturn('UPID:del'); // exactly one destroy
    $service->shouldReceive('isVmDeleted')->andReturn(...$isDeleted);

    $job = (new DeleteVmJob($step))->setJob(fakeQueueJob());

    $job->handle($service, deleteTask(), ownGuest(), app(MigrationLeftoverService::class)); // destroy + not gone yet → released
    expect($step->fresh()->task_upid)->toBe('UPID:del')
        ->and($step->fresh()->status)->toBe(DeploymentStatus::RUNNING);

    $job->handle($service, deleteTask($exitStatus), ownGuest(), app(MigrationLeftoverService::class)); // gone → completed
    expect($step->fresh()->status)->toBe(DeploymentStatus::COMPLETED);
})->with([
    'the node no longer lists it' => [null, [false, true]],
    // The node's list is a few seconds behind.
    'its task is over' => ['OK', [false]],
]);

it('fails the step with Proxmox\'s reason when the delete task fails', function (): void {
    [$step] = makeStepFor('delete-vm');

    $service = Mockery::mock(ServerBuildService::class);
    $service->shouldReceive('delete')->once()->andReturn('UPID:del');
    $service->shouldNotReceive('isVmDeleted');

    $queueJob = Mockery::mock(Job::class)->shouldIgnoreMissing();
    $queueJob->shouldReceive('fail')->once()->with(Mockery::on(
        fn (Throwable $e) => $e->getMessage() === "Proxmox couldn't delete the VM: can't remove VM 100 - protection mode enabled",
    ));
    $queueJob->shouldNotReceive('release');

    (new DeleteVmJob($step))->setJob($queueJob)
        ->handle($service, deleteTask("can't remove VM 100 - protection mode enabled"), ownGuest(), app(MigrationLeftoverService::class));
});

it('treats an already-gone guest as already deleted', function (): void {
    [$step] = makeStepFor('delete-vm');

    $service = Mockery::mock(ServerBuildService::class);
    $service->shouldReceive('delete')->andThrow(nonexistentVmError());

    $job = (new DeleteVmJob($step))->setJob(fakeQueueJob());
    $job->handle($service, deleteTask(), ownGuest(), app(MigrationLeftoverService::class));

    expect($step->fresh()->status)->toBe(DeploymentStatus::COMPLETED);
});

/** Proxmox refusing a create because the VMID is taken, the way it says it. */
function vmidTakenError(int $vmid): RequestException
{
    return new RequestException(
        new Response(new PsrResponse(500, [], null, '1.1', "VM {$vmid} already exists on node 'pve'")),
    );
}

/** Tasks that are all still running. */
function idleTasks(): ProxmoxTaskWatcher
{
    return tap(Mockery::mock(ProxmoxTaskWatcher::class), function ($tasks): void {
        $tasks->shouldReceive('finished')->andReturn(null);
    });
}

function importResidency(): ImageResidencyService
{
    return tap(Mockery::mock(ImageResidencyService::class), function ($residency): void {
        $residency->shouldReceive('volids')->andReturn(['system' => 'local:import/image.qcow2']);
    });
}

it('moves the server to a new VMID and creates it there when another guest took its own', function (): void {
    [$step, $server] = makeStepFor('import');
    $server->forceFill(['vmid' => 150])->save();

    $service = Mockery::mock(ServerBuildService::class);
    $service->shouldReceive('build')->once()
        ->withArgs(fn ($built) => $built->vmid === 150)
        ->andThrow(vmidTakenError(150));
    $service->shouldReceive('guestAtVmid')->andReturn(VmidOwner::ANOTHER_GUEST);
    $service->shouldReceive('build')->once()
        ->withArgs(fn ($built) => $built->vmid === 151)
        ->andReturn('UPID:import:new');
    $service->shouldReceive('getImportProgress')->andReturn([0, 0]);
    $service->shouldReceive('isVmCreated')->andReturn(false);

    $vmids = Mockery::mock(VmidAllocator::class);
    $vmids->shouldReceive('reassign')->once()->andReturnUsing(function ($server) {
        $server->forceFill(['vmid' => 151])->save();

        return 151;
    });

    $residency = Mockery::mock(ImageResidencyService::class);
    $residency->shouldReceive('volids')->andReturn(['system' => 'local:import/image.qcow2']);

    (new ImportVmJob($step))->setJob(fakeQueueJob())->handle($service, $residency, $vmids, idleTasks());

    expect($server->fresh()->vmid)->toBe(151)
        ->and($step->fresh()->task_upid)->toBe('UPID:import:new');
});

/*
 * A create Proxmox accepted and the panel never heard back about: the request timed out, or the
 * worker stopped before it recorded the task. The guest at the VMID is the server's own. Moving
 * the server would leave that guest behind with nothing to delete it, and build a second one.
 */
it('resumes a create that is already running instead of moving the server', function (): void {
    [$step, $server] = makeStepFor('import');
    $server->forceFill(['vmid' => 150])->save();

    $service = Mockery::mock(ServerBuildService::class);
    $service->shouldReceive('build')->once()->andThrow(vmidTakenError(150));
    $service->shouldReceive('guestAtVmid')->andReturn(VmidOwner::THIS_SERVER);
    $service->shouldReceive('findCreateTask')->once()->andReturn('UPID:import:running');
    $service->shouldReceive('getImportProgress')->with(Mockery::any(), 'UPID:import:running')->andReturn([10, 100]);
    $service->shouldReceive('isVmCreated')->andReturn(false, true);

    $vmids = Mockery::mock(VmidAllocator::class);
    $vmids->shouldNotReceive('reassign');

    $job = (new ImportVmJob($step))->setJob(fakeQueueJob());
    $job->handle($service, importResidency(), $vmids, idleTasks());

    expect($server->fresh()->vmid)->toBe(150)
        ->and($step->fresh()->task_upid)->toBe('UPID:import:running');

    $job->handle($service, importResidency(), $vmids, idleTasks());

    expect($step->fresh()->status)->toBe(DeploymentStatus::COMPLETED);
});

it('starts over when the create it resumed turns out to be another guest\'s', function (): void {
    [$step] = makeStepFor('import');
    $step->update(['status' => DeploymentStatus::RUNNING, 'task_upid' => 'UPID:import:theirs']);

    $service = Mockery::mock(ServerBuildService::class);
    $service->shouldReceive('getImportProgress')->andReturn([0, 0]);
    $service->shouldReceive('isVmCreated')->andReturn(true);
    $service->shouldReceive('guestAtVmid')->andReturn(VmidOwner::ANOTHER_GUEST);

    (new ImportVmJob($step))->setJob(fakeQueueJob())
        ->handle($service, importResidency(), Mockery::mock(VmidAllocator::class), idleTasks());

    expect($step->fresh())->task_upid->toBeNull()->status->toBe(DeploymentStatus::RUNNING);
});

it('keeps the VMID when it cannot tell whose the guest there is', function (): void {
    [$step, $server] = makeStepFor('import');
    $server->forceFill(['vmid' => 150])->save();

    $service = Mockery::mock(ServerBuildService::class);
    $service->shouldReceive('build')->once()->andThrow(vmidTakenError(150));
    $service->shouldReceive('guestAtVmid')->andReturn(VmidOwner::UNKNOWN);

    $vmids = Mockery::mock(VmidAllocator::class);
    $vmids->shouldNotReceive('reassign');

    expect(fn () => (new ImportVmJob($step))->setJob(fakeQueueJob())->handle($service, importResidency(), $vmids, idleTasks()))
        ->toThrow(RequestException::class);
    expect($server->fresh()->vmid)->toBe(150);
});

it('tells whose guest is at the VMID from the guest\'s own config', function (array|string $config, VmidOwner $owner): void {
    [, , $server] = createServerModel();
    $server->forceFill(['hostname' => 'web1', 'smbios_uuid' => '6a1b2c3d-0000-4000-8000-000000000001'])->save();
    fakeProxmox(['*/config' => is_array($config)
        ? Http::response(['data' => $config])
        : Http::response(['data' => null, 'message' => $config], 500)]);

    expect(app(ServerBuildService::class)->guestAtVmid($server))->toBe($owner);
})->with([
    'still being created, with nothing but the lock written' => [['lock' => 'create'], VmidOwner::THIS_SERVER],
    'the server\'s identity' => [
        ['name' => 'web1', 'smbios1' => 'uuid=6A1B2C3D-0000-4000-8000-000000000001'],
        VmidOwner::THIS_SERVER,
    ],
    'only the server\'s name' => [['name' => 'web1', 'smbios1' => 'uuid=ffffffff-0000-4000-8000-000000000001'], VmidOwner::UNKNOWN],
    'another guest' => [['name' => 'db', 'smbios1' => 'uuid=ffffffff-0000-4000-8000-000000000001'], VmidOwner::ANOTHER_GUEST],
    'a container, or a guest on another node' => [
        "Configuration file 'nodes/pve/qemu-server/100.conf' does not exist",
        VmidOwner::ANOTHER_GUEST,
    ],
    'an error' => ['internal error', VmidOwner::UNKNOWN],
]);

it('fails the import with Proxmox\'s reason when the create task fails', function (): void {
    [$step] = makeStepFor('import');
    $step->update(['status' => DeploymentStatus::RUNNING, 'task_upid' => 'UPID:import:abc']);
    fakeProxmox(['*/tasks/*/status' => Http::response(taskStatusFixture(['exitstatus' => 'storage is full']))]);

    $queueJob = Mockery::mock(Job::class)->shouldIgnoreMissing();
    $queueJob->shouldReceive('fail')->once()->with(Mockery::on(
        fn (Throwable $e) => $e->getMessage() === "Proxmox couldn't create the VM: storage is full",
    ));
    $queueJob->shouldNotReceive('release');

    app()->call([(new ImportVmJob($step))->setJob($queueJob), 'handle']);
});

/*
 * The download step only watched for the file, so a download that had failed sat at 100% until
 * the step's three hours ran out.
 */
describe('a finished image download whose file is missing', function (): void {
    beforeEach(function (): void {
        [$this->step] = makeStepFor('import');
        $this->step->update(['name' => 'fetch-image', 'status' => DeploymentStatus::RUNNING, 'task_upid' => 'UPID:download']);

        $this->residency = Mockery::mock(ImageResidencyService::class);
        $this->residency->shouldReceive('isResident')->andReturn(false);
        app()->instance(ImageResidencyService::class, $this->residency);

        $this->queueJob = Mockery::mock(Job::class)->shouldIgnoreMissing();
        $this->run = fn () => app()->call([(new FetchImageJob($this->step))->setJob($this->queueJob), 'handle']);
    });

    it('fails with the reason when the download failed', function (): void {
        fakeProxmox(['*/tasks/*/status' => Http::response(taskStatusFixture(['exitstatus' => 'download failed: 404 Not Found']))]);
        $this->queueJob->shouldReceive('fail')->once()->with(Mockery::on(
            fn (Throwable $e) => $e->getMessage() === "The node couldn't download the image: download failed: 404 Not Found",
        ));
        $this->queueJob->shouldNotReceive('release');

        ($this->run)();
    });

    it('does not fail for a download that ended because the rebuild was canceled', function (): void {
        fakeProxmox(['*/tasks/*/status' => Http::response(taskStatusFixture(['exitstatus' => 'unexpected status']))]);
        $this->step->deployment->forceFill(['context->cancel_requested' => true])->save();
        $this->queueJob->shouldNotReceive('fail');
        $this->queueJob->shouldNotReceive('release');

        ($this->run)();
    });

    it('says what the node got instead of the image', function (): void {
        fakeProxmox([
            '*/tasks/*/status' => Http::response(taskStatusFixture(['exitstatus' => "checksum mismatch: got 'a' != expect 'b'"])),
            '*/tasks/*/log*' => Http::response(['data' => [['n' => 1, 't' => 'Length: 2954 (2.9K) [text/html]']]]),
        ]);
        $this->queueJob->shouldReceive('fail')->once()->with(Mockery::on(
            fn (Throwable $e) => $e->getMessage() === "The node couldn't download the image: Got a web page of 2,954 bytes instead of the file.",
        ));

        ($this->run)();
    });

    it('gives a download that succeeded a moment for the image\'s other disk, then fails', function (): void {
        fakeProxmox();
        $this->queueJob->shouldReceive('release')->once();
        $this->queueJob->shouldReceive('fail')->once();

        ($this->run)();
        $this->travel(3)->minutes();
        ($this->run)();
    });
});

it('fails the create, rather than renumber, for any other error', function (): void {
    [$step, $server] = makeStepFor('import');

    $service = Mockery::mock(ServerBuildService::class);
    $service->shouldReceive('build')->once()->andThrow(nonexistentVmError());

    $vmids = Mockery::mock(VmidAllocator::class);
    $vmids->shouldNotReceive('reassign');

    $residency = Mockery::mock(ImageResidencyService::class);
    $residency->shouldReceive('volids')->andReturn(['system' => 'local:import/image.qcow2']);

    expect(fn () => (new ImportVmJob($step))->setJob(fakeQueueJob())->handle($service, $residency, $vmids, idleTasks()))
        ->toThrow(RequestException::class);
});
