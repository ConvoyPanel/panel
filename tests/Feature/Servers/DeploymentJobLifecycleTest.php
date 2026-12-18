<?php

use App\Data\Server\Proxmox\Activity\TaskData;
use App\Data\Server\Proxmox\ServerStateData;
use App\Enums\Server\DeploymentStatus;
use App\Enums\Server\DeploymentType;
use App\Enums\Server\PowerCommand;
use App\Enums\Server\PowerState;
use App\Exceptions\Proxmox\RequestException;
use App\Jobs\Server\DeleteVmJob;
use App\Jobs\Server\ImportVmJob;
use App\Jobs\Server\StopVmJob;
use App\Models\Deployment;
use App\Models\ImageDefinition;
use App\Models\ImageGroup;
use App\Services\Images\ImageResidencyService;
use App\Services\Proxmox\Server\ProxmoxActivityClient;
use App\Services\Proxmox\Server\ProxmoxPowerClient;
use App\Services\Proxmox\Server\ProxmoxServerClient;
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

it('starts the import once, then resumes polling the same task to completion', function () {
    [$step] = makeStepFor('import');

    $service = Mockery::mock(ServerBuildService::class);
    $service->shouldReceive('build')->once()->andReturn('UPID:import:abc'); // exactly once across both runs
    $service->shouldReceive('getImportProgress')->andReturn([40, 100]);
    $service->shouldReceive('isVmCreated')->andReturn(false, true);

    $residency = Mockery::mock(ImageResidencyService::class);
    $residency->shouldReceive('volids')->andReturn(['system' => 'local:import/image.qcow2']);

    $job = (new ImportVmJob($step))->setJob(fakeQueueJob());

    $job->handle($service, $residency, app(VmidAllocator::class)); // kick + first poll: not created yet → released
    $step->refresh();
    expect($step->task_upid)->toBe('UPID:import:abc')
        ->and($step->status)->toBe(DeploymentStatus::RUNNING)
        ->and($step->progress_total)->toBe(100)
        ->and($step->progress_current)->toBe(40);

    $job->handle($service, $residency, app(VmidAllocator::class)); // second poll: created → completed, no rebuild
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
        'endtime' => $exitStatus === null ? null : 1700000001,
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

it('kills the guest once, then completes when it reports stopped', function () {
    [$step] = makeStepFor('stop-vm');

    $power = Mockery::mock(ProxmoxPowerClient::class);
    $power->shouldReceive('setServer')->andReturnSelf();
    $power->shouldReceive('send')->once()->with(PowerCommand::KILL)->andReturn('UPID:stop'); // exactly one KILL
    $power->shouldNotReceive('shutDownOrKill');

    $client = stoppingGuest();
    $activity = stopTask();

    $job = (new StopVmJob($step))->setJob(fakeQueueJob());

    $job->handle($power, $client, $activity); // kill + still running → released
    expect($step->fresh()->task_upid)->toBe('UPID:stop')
        ->and($step->fresh()->status)->toBe(DeploymentStatus::RUNNING);

    $job->handle($power, $client, $activity); // stopped → completed
    expect($step->fresh()->status)->toBe(DeploymentStatus::COMPLETED);
});

it('shuts a graceful stop\'s guest down once, with Proxmox killing it only after the timeout', function () {
    [$step] = makeStepFor('stop-vm');

    $power = Mockery::mock(ProxmoxPowerClient::class);
    $power->shouldReceive('setServer')->andReturnSelf();
    $power->shouldReceive('shutDownOrKill')->once()->with(StopVmJob::SHUTDOWN_TIMEOUT)->andReturn('UPID:shutdown');
    $power->shouldNotReceive('send');

    $client = stoppingGuest();
    $activity = stopTask();

    $job = (new StopVmJob($step, graceful: true))->setJob(fakeQueueJob());

    $job->handle($power, $client, $activity); // shutting down → released
    expect($step->fresh()->task_upid)->toBe('UPID:shutdown')
        ->and($step->fresh()->status)->toBe(DeploymentStatus::RUNNING);

    $job->handle($power, $client, $activity); // stopped → completed
    expect($step->fresh()->status)->toBe(DeploymentStatus::COMPLETED);
});

it('asks Proxmox for a shutdown that ends in a kill', function () {
    fakeProxmox();
    [, , $server] = createServerModel();

    app(ProxmoxPowerClient::class)->setServer($server)->shutDownOrKill(StopVmJob::SHUTDOWN_TIMEOUT);

    Http::assertSent(fn (Request $request) => $request->method() === 'POST'
        && str_ends_with($request->url(), "/qemu/{$server->vmid}/status/shutdown")
        && $request->data() === ['timeout' => 120, 'forceStop' => true]);
});

it('waits past the shutdown timeout before giving up on a graceful stop', function () {
    [$step] = makeStepFor('stop-vm');

    $kill = (new StopVmJob($step))->retryUntil();
    $shutdown = (new StopVmJob($step, graceful: true))->retryUntil();

    expect($kill->diffInSeconds($shutdown))->toBeGreaterThanOrEqual(StopVmJob::SHUTDOWN_TIMEOUT - 1);
});

it('fails the step with Proxmox\'s reason when the stop task fails', function () {
    [$step] = makeStepFor('stop-vm');

    $power = Mockery::mock(ProxmoxPowerClient::class);
    $power->shouldReceive('setServer')->andReturnSelf();
    $power->shouldReceive('shutDownOrKill')->once()->andReturn('UPID:shutdown');

    $client = Mockery::mock(ProxmoxServerClient::class);
    $client->shouldReceive('setServer')->andReturnSelf();
    $client->shouldReceive('getState')->andReturn(new ServerStateData(PowerState::RUNNING, 0.0, 0, 0, 0));

    $queueJob = Mockery::mock(Job::class)->shouldIgnoreMissing();
    $queueJob->shouldReceive('fail')->once()->with(Mockery::on(
        fn (Throwable $e) => $e->getMessage() === 'Proxmox could not stop this guest: VM is locked (backup)',
    ));
    $queueJob->shouldNotReceive('release');

    (new StopVmJob($step, graceful: true))->setJob($queueJob)
        ->handle($power, $client, stopTask('VM is locked (backup)'));
});

it('treats an already-gone guest as already stopped', function () {
    [$step] = makeStepFor('stop-vm');

    $power = Mockery::mock(ProxmoxPowerClient::class);
    $power->shouldReceive('setServer')->andReturnSelf();
    $power->shouldReceive('send')->andThrow(nonexistentVmError());

    $job = (new StopVmJob($step))->setJob(fakeQueueJob());
    $job->handle($power, Mockery::mock(ProxmoxServerClient::class), Mockery::mock(ProxmoxActivityClient::class));

    expect($step->fresh()->status)->toBe(DeploymentStatus::COMPLETED);
});

it('destroys the guest once, then completes when it is gone', function () {
    [$step] = makeStepFor('delete-vm');

    $service = Mockery::mock(ServerBuildService::class);
    // Exactly one destroy, taking the server's leftover disks with it.
    $service->shouldReceive('delete')->once()->with(Mockery::any(), true)->andReturn('UPID:del');
    $service->shouldReceive('isVmDeleted')->andReturn(false, true);

    $job = (new DeleteVmJob($step))->setJob(fakeQueueJob());

    $job->handle($service); // destroy + not gone yet → released
    expect($step->fresh()->task_upid)->toBe('UPID:del')
        ->and($step->fresh()->status)->toBe(DeploymentStatus::RUNNING);

    $job->handle($service); // gone → completed
    expect($step->fresh()->status)->toBe(DeploymentStatus::COMPLETED);
});

it('treats an already-gone guest as already deleted', function () {
    [$step] = makeStepFor('delete-vm');

    $service = Mockery::mock(ServerBuildService::class);
    $service->shouldReceive('delete')->andThrow(nonexistentVmError());

    $job = (new DeleteVmJob($step))->setJob(fakeQueueJob());
    $job->handle($service);

    expect($step->fresh()->status)->toBe(DeploymentStatus::COMPLETED);
});

/** Proxmox refusing a create because the VMID is taken, the way it says it. */
function vmidTakenError(int $vmid): RequestException
{
    return new RequestException(
        new Response(new PsrResponse(500, [], null, '1.1', "VM {$vmid} already exists on node 'pve'")),
    );
}

/**
 * Fakes the cluster's guest list with one guest at VMID, as Proxmox lists it.
 *
 * @param  array<string, mixed>  $guest
 */
function fakeGuestAt(int $vmid, array $guest): void
{
    Http::fake(['*/cluster/resources*' => Http::response(['data' => [
        ['id' => "qemu/{$vmid}", 'type' => 'qemu', 'vmid' => $vmid, 'node' => 'pve', ...$guest],
    ]])]);
}

it('moves the server to a new VMID and creates it there when another guest took its own', function () {
    [$step, $server] = makeStepFor('import');
    $server->forceFill(['vmid' => 150])->save();
    fakeGuestAt(150, ['name' => 'made-in-the-proxmox-ui']);

    $service = Mockery::mock(ServerBuildService::class);
    $service->shouldReceive('build')->once()
        ->withArgs(fn ($built) => $built->vmid === 150)
        ->andThrow(vmidTakenError(150));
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

    (new ImportVmJob($step))->setJob(fakeQueueJob())->handle($service, $residency, $vmids);

    expect($server->fresh()->vmid)->toBe(151)
        ->and($step->fresh()->task_upid)->toBe('UPID:import:new');
});

/*
 * A create Proxmox accepted, by a worker that stopped before it recorded the task, leaves the
 * server's own guest at its VMID. Moving the server would leave that guest behind with nothing
 * to delete it.
 */
it('keeps the VMID when the guest there could be the server\'s own', function (array $guest) {
    [$step, $server] = makeStepFor('import');
    $server->forceFill(['vmid' => 150])->save();
    // Pest calls a closure in a dataset before the test runs, so the server's name is filled in here.
    fakeGuestAt(150, array_map(fn ($value) => $value === ':hostname' ? $server->hostname : $value, $guest));

    $service = Mockery::mock(ServerBuildService::class);
    $service->shouldReceive('build')->once()->andThrow(vmidTakenError(150));

    $vmids = Mockery::mock(VmidAllocator::class);
    $vmids->shouldNotReceive('reassign');

    $residency = Mockery::mock(ImageResidencyService::class);
    $residency->shouldReceive('volids')->andReturn(['system' => 'local:import/image.qcow2']);

    expect(fn () => (new ImportVmJob($step))->setJob(fakeQueueJob())->handle($service, $residency, $vmids))
        ->toThrow(RequestException::class);
    expect($server->fresh()->vmid)->toBe(150);
})->with([
    'still being created' => [['name' => 'anything', 'lock' => 'create']],
    'named like the server' => [['name' => ':hostname']],
]);

it('fails the create, rather than renumber, for any other error', function () {
    [$step, $server] = makeStepFor('import');

    $service = Mockery::mock(ServerBuildService::class);
    $service->shouldReceive('build')->once()->andThrow(nonexistentVmError());

    $vmids = Mockery::mock(VmidAllocator::class);
    $vmids->shouldNotReceive('reassign');

    $residency = Mockery::mock(ImageResidencyService::class);
    $residency->shouldReceive('volids')->andReturn(['system' => 'local:import/image.qcow2']);

    expect(fn () => (new ImportVmJob($step))->setJob(fakeQueueJob())->handle($service, $residency, $vmids))
        ->toThrow(RequestException::class);
});
