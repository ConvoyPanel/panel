<?php

use App\Enums\Server\DeploymentStatus;
use App\Enums\Server\DeploymentType;
use App\Enums\Server\PowerCommand;
use App\Enums\Server\PowerState;
use App\Enums\Server\ProgressMode;
use App\Enums\Server\ServerFlagReason;
use App\Enums\Server\SuspensionAction;
use App\Jobs\Node\PollNodeStatusJob;
use App\Jobs\Server\ReadGuestStateJob;
use App\Jobs\Server\SendPowerCommandJob;
use App\Jobs\Server\StartMigratedGuestJob;
use App\Services\Nodes\GuestStateCache;
use App\Services\Servers\ServerSuspensionService;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/** What the lists and the API say about a server between two polls of its node. */
beforeEach(function (): void {
    [, , $this->server] = createServerModel();
    $this->server->refresh();
    $this->answers = function (string $status, array $task = []): void {
        Http::swap(new Factory);
        fakeProxmox([
            '*/status/current' => Http::response(['data' => ['status' => $status, 'uptime' => 5, 'cpu' => 0, 'maxmem' => 1, 'mem' => 0]]),
            '*/tasks/*/status' => Http::response(taskStatusFixture($task)),
        ]);
    };
    $this->starting = function (DeploymentType $type, bool $starts = true) {
        $deployment = $this->server->deployments()->create([
            'type' => $type,
            'status' => DeploymentStatus::RUNNING,
            'should_start_on_completion' => $starts,
            'requested_at' => now(),
        ]);

        return [$deployment, $deployment->addSteps([[
            'name' => 'start-vm',
            'status' => DeploymentStatus::PENDING,
            'progress_mode' => ProgressMode::INDETERMINATE,
        ]])[0]];
    };
    $this->listed = fn () => app(GuestStateCache::class)->stateFor($this->server);
    app(GuestStateCache::class)->observe($this->server, PowerState::STOPPED);
});

it('is read again after a server is suspended, unsuspended or sent a power command', function (Closure $act): void {
    Queue::fake();
    ($this->answers)('running');

    $act->call($this);

    Queue::assertPushed(ReadGuestStateJob::class, fn (ReadGuestStateJob $job) => $job->serverId === $this->server->id
        && $job->upid !== null
        && $job->delay === ReadGuestStateJob::DELAY_SECONDS);
})->with([
    'suspend' => [fn () => app(ServerSuspensionService::class)->toggle($this->server)],
    'unsuspend' => [function (): void {
        $this->server->update(['suspended_at' => now(), 'is_started_on_unsuspend' => true]);
        app(ServerSuspensionService::class)->toggle($this->server, SuspensionAction::UNSUSPEND);
    }],
    'power command' => [fn () => $this->actingAs(admin())
        ->postJson("/api/admin/servers/{$this->server->uuid}/power", ['command' => PowerCommand::START->value])
        ->assertNoContent()],
]);

it('is not read during a restart, when the guest is off for a moment', function (): void {
    Queue::fake();
    ($this->answers)('running');

    $this->actingAs(admin())
        ->postJson("/api/admin/servers/{$this->server->uuid}/power", ['command' => PowerCommand::RESTART->value])
        ->assertNoContent();

    Queue::assertNotPushed(ReadGuestStateJob::class);
});

it('waits for the task that starts the guest', function (): void {
    ($this->answers)('running', ['status' => 'running', 'exitstatus' => null]);
    $job = (new ReadGuestStateJob($this->server->id, 'UPID:start'))->withFakeQueueInteractions();

    app()->call([$job, 'handle']);

    $job->assertReleased();
    expect(($this->listed)())->toBe(PowerState::STOPPED);

    ($this->answers)('running');
    app()->call([new ReadGuestStateJob($this->server->id, 'UPID:start'), 'handle']);

    expect(($this->listed)())->toBe(PowerState::RUNNING);
});

it('looks again when the start has ended and the guest does not run yet', function (): void {
    ($this->answers)('stopped', ['type' => 'qmstart']);
    $job = (new ReadGuestStateJob($this->server->id, 'UPID:start'))->withFakeQueueInteractions();

    app()->call([$job, 'handle']);

    $job->assertReleased(3);

    // One that was stopped is as it should be.
    ($this->answers)('stopped', ['type' => 'qmstop']);
    $job = (new ReadGuestStateJob($this->server->id, 'UPID:stop'))->withFakeQueueInteractions();

    app()->call([$job, 'handle']);

    $job->assertNotReleased();
});

it('waits for the start at the end of an install or a restore', function (DeploymentType $type): void {
    Queue::fake();
    fakeProxmox(['*/status/start*' => Http::response(['data' => 'UPID:start'])]);
    [$deployment, $step] = ($this->starting)($type);

    app()->call([new SendPowerCommandJob($step, PowerCommand::START), 'handle']);
    $deployment->complete();

    // Read any earlier, the guest is still off.
    Queue::assertPushedTimes(ReadGuestStateJob::class, 1);
    Queue::assertPushed(ReadGuestStateJob::class, fn (ReadGuestStateJob $job) => $job->upid === 'UPID:start');
    expect(($this->listed)())->toBe(PowerState::RUNNING);
})->with([DeploymentType::INSTALL, DeploymentType::RESTORE]);

it('does not say that a restored guest runs when its start was refused', function (): void {
    Queue::fake();
    [$deployment] = ($this->starting)(DeploymentType::RESTORE);

    $deployment->complete();

    expect(($this->listed)())->toBe(PowerState::STOPPED);
    Queue::assertPushed(ReadGuestStateJob::class, fn (ReadGuestStateJob $job) => $job->upid === null);
});

it('leaves it to the next poll when the node does not answer', function (): void {
    fakeProxmox(['*' => Http::failedConnection()]);

    app()->call([new ReadGuestStateJob($this->server->id), 'handle']);

    expect(($this->listed)())->toBe(PowerState::STOPPED);
});

it('says that a moved server runs once it does', function (): void {
    ($this->answers)('running');
    [$deployment, $step] = ($this->starting)(DeploymentType::MIGRATE, false);

    app()->call([new StartMigratedGuestJob($step), 'handle']);

    expect(($this->listed)())->toBe(PowerState::RUNNING);

    Queue::fake();
    $deployment->complete();

    Queue::assertPushed(ReadGuestStateJob::class);
});

it('has the node polled once a server whose VM was gone has one again', function (DeploymentType $type): void {
    Queue::fake();
    [$deployment] = ($this->starting)($type, starts: false);
    $deployment->complete();

    Queue::assertNotPushed(PollNodeStatusJob::class);

    $this->server->raiseFlag(ServerFlagReason::GUEST_MISSING, []);
    [$deployment] = ($this->starting)($type, starts: false);
    $deployment->complete();

    // The poll compares the VM before it lifts the flag.
    Queue::assertPushedTimes(PollNodeStatusJob::class, 1);
    expect($this->server->fresh()->flag_reason)->toBe(ServerFlagReason::GUEST_MISSING);
})->with([DeploymentType::REINSTALL, DeploymentType::RESTORE]);
