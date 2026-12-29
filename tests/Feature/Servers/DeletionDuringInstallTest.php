<?php

use App\Enums\Server\DeploymentStatus;
use App\Enums\Server\DeploymentType;
use App\Enums\Server\PowerCommand;
use App\Enums\Server\ServerLifecycle;
use App\Exceptions\Http\RefusedException;
use App\Exceptions\Http\Server\GuestIdentityException;
use App\Jobs\Middleware\StopWithDeletion;
use App\Jobs\Server\CompleteDeploymentJob;
use App\Jobs\Server\ImportVmJob;
use App\Jobs\Server\SendPowerCommandJob;
use App\Jobs\Server\StopVmJob;
use App\Models\Deployment;
use App\Models\DeploymentStep;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use App\Services\Servers\RebuildCancellationService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/*
| Proxmox writes an empty config with the lock `create` when it starts creating a VM, and the
| UUID that says whose it is only once the disks are in place. A server can be deleted in between.
*/

const INSTALL_UUID = '5c8b1f0e-6a0c-4f43-9a36-3f3b3c1f9a10';

beforeEach(function (): void {
    Queue::fake();
    [, , $this->server] = createServerModel();
    $this->server->update(['lifecycle' => ServerLifecycle::INSTALLING, 'smbios_uuid' => INSTALL_UUID]);

    $this->install = $this->server->deployments()->create([
        'type' => DeploymentType::INSTALL,
        'status' => DeploymentStatus::RUNNING,
        'should_start_on_completion' => true,
        'requested_at' => now(),
        'started_at' => now(),
    ]);
    $this->import = $this->install->addSteps([
        ['name' => 'import', 'status' => DeploymentStatus::RUNNING, 'started_at' => now(), 'task_upid' => 'UPID:create'],
    ])[0];

    // What the node says of the VM, or null when it has none.
    $this->config = ['lock' => 'create'];

    Http::fake([
        '*/config' => fn () => $this->config === null
            ? Http::response(['data' => null, 'message' => "Configuration file 'nodes/pve/qemu-server/100.conf' does not exist"], 500)
            : Http::response(['data' => $this->config]),
        '*/pending' => Http::response(['data' => []]),
        '*/status/current' => Http::response(['data' => serverStateFixture(['status' => 'stopped', 'uptime' => 0])]),
        '*/tasks/*/status' => Http::response(taskStatusFixture()),
        '*' => Http::response(['data' => 'UPID:stop']),
    ]);

    /** Deletes the server and returns the step that stops its VM. */
    $this->deletion = function (): DeploymentStep {
        $this->actingAs(admin())->deleteJson("/api/admin/servers/{$this->server->uuid}")->assertNoContent();

        return $this->server->deployments()->where('type', DeploymentType::DELETE)->sole()
            ->steps()->where('name', 'stop-vm')->sole();
    };
    $this->stop = function (DeploymentStep $step): StopVmJob {
        $job = (new StopVmJob($step->fresh()))->withFakeQueueInteractions();
        app()->call([$job, 'handle']);

        return $job;
    };
    $this->writes = fn (): array => Http::recorded(fn (Request $request) => $request->method() !== 'GET')
        ->map(fn (array $pair) => $pair[0]->method().' '.basename($pair[0]->url()))->values()->all();
});

it('waits for the VM that is being created, then stops it', function (): void {
    $step = ($this->deletion)();

    ($this->stop)($step)->assertReleased(3)->assertNotFailed();
    expect($step->fresh()->status)->toBe(DeploymentStatus::RUNNING)
        ->and($this->server->fresh()->flagged_at)->toBeNull()
        ->and(($this->writes)())->toBe([]);

    $this->config = ['smbios1' => 'uuid='.INSTALL_UUID, 'name' => 'server'];

    ($this->stop)($step)->assertNotReleased();
    expect($step->fresh()->status)->toBe(DeploymentStatus::COMPLETED)
        ->and(($this->writes)())->toBe(['POST stop']);
});

it('leaves a VM alone that turns out to be another one\'s', function (): void {
    $step = ($this->deletion)();
    ($this->stop)($step)->assertReleased(3);

    $this->config = ['smbios1' => 'uuid=99999999-4b5e-48b5-bc59-83a7ce139fbd', 'name' => 'someone-else'];

    ($this->stop)($step)->assertNotReleased();
    expect($step->fresh()->status)->toBe(DeploymentStatus::COMPLETED)
        ->and(($this->writes)())->toBe([]);
});

it('finds no VM once its creation failed', function (): void {
    $step = ($this->deletion)();
    ($this->stop)($step)->assertReleased(3);

    $this->config = null;

    ($this->stop)($step)->assertNotReleased();
    expect($step->fresh()->status)->toBe(DeploymentStatus::COMPLETED)
        ->and(($this->writes)())->toBe([]);
});

it('gives up on a VM that is still being created after half an hour', function (): void {
    $step = ($this->deletion)();
    ($this->stop)($step)->assertReleased(3);

    $this->travel(31)->minutes();

    expect(fn () => ($this->stop)($step))->toThrow(GuestIdentityException::class)
        ->and(($this->writes)())->toBe([]);
});

it('waits for a step of the install that is still running', function (): void {
    // The create was sent and hasn't been answered. It has been tried for a while.
    $this->import->update(['task_upid' => null, 'started_at' => now()->subMinutes(10)]);
    $this->config = null;
    $step = ($this->deletion)();

    ($this->stop)($step)->assertReleased(3);

    // Its worker is gone.
    $this->travel(4)->minutes();
    ($this->stop)($step)->assertNotReleased();

    expect($step->fresh()->status)->toBe(DeploymentStatus::COMPLETED);
});

it('ends the install, so that nothing starts the VM again', function (): void {
    Webhook::create(['url' => 'https://hooks.example.test', 'events' => ['server.*'], 'secret' => Webhook::generateSecret()]);
    $start = $this->install->addSteps([['name' => 'start-vm', 'status' => DeploymentStatus::PENDING]])[0];
    ($this->deletion)();

    foreach ([new ImportVmJob($this->import), new SendPowerCommandJob($start, PowerCommand::START), new CompleteDeploymentJob($this->install->fresh())] as $job) {
        $job->withFakeQueueInteractions();
        $job->chained = ['the next step'];
        $middleware = collect($job->middleware())->first(fn (object $middleware) => $middleware instanceof StopWithDeletion);

        $middleware->handle($job, fn () => throw new LogicException('The job ran.'));

        expect($job->chained)->toBe([]);
        $job->assertNotFailed()->assertNotReleased();
    }

    expect($this->install->fresh()->status)->toBe(DeploymentStatus::FAILED)
        ->and($start->fresh()->error_code)->toBe('canceled')
        ->and($this->server->fresh()->lifecycle)->toBe(ServerLifecycle::DELETING)
        ->and(($this->writes)())->toBe([])
        // Nobody hears that the installation of a deleted server failed.
        ->and(WebhookDelivery::query()->count())->toBe(0);
});

it('leaves the server to its deletion when a step of the install ends late', function (Closure $end): void {
    ($this->deletion)();

    $end(Deployment::query()->findOrFail($this->install->id));

    expect($this->server->fresh()->lifecycle)->toBe(ServerLifecycle::DELETING)
        ->and($this->install->fresh()->status)->toBe(DeploymentStatus::FAILED);
})->with([
    'and fails' => [fn (Deployment $install) => $install->fail()],
    'and is the last' => [fn (Deployment $install) => $install->complete()],
]);

it('doesn\'t cancel the rebuild of a server that is being deleted', function (): void {
    $this->install->update(['type' => DeploymentType::REINSTALL]);
    $this->import->update(['name' => 'fetch-image']);
    ($this->deletion)();

    expect(fn () => app(RebuildCancellationService::class)->cancel($this->server))->toThrow(RefusedException::class)
        ->and($this->server->fresh()->lifecycle)->toBe(ServerLifecycle::DELETING);
});

it('says what a server is busy with when it can\'t be deleted', function (ServerLifecycle $lifecycle, string $message): void {
    $this->server->update(['lifecycle' => $lifecycle]);

    $this->actingAs(admin())->deleteJson("/api/admin/servers/{$this->server->uuid}")
        ->assertConflict()->assertJsonPath('code', 'server_busy')->assertJsonPath('message', $message);

    expect($this->server->fresh()->lifecycle)->toBe($lifecycle);
})->with([
    [ServerLifecycle::RESTORING_BACKUP, 'This server is being restored from a backup. Try again when that has finished.'],
    [ServerLifecycle::MIGRATING, 'This server is being migrated. Try again when that has finished.'],
    [ServerLifecycle::DELETING, 'This server is being deleted.'],
]);
