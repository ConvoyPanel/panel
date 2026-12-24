<?php

use App\Enums\Server\DeploymentStatus;
use App\Enums\Server\DeploymentType;
use App\Enums\Server\PowerCommand;
use App\Enums\Server\PowerState;
use App\Enums\Server\ProgressMode;
use App\Enums\Server\SuspensionAction;
use App\Jobs\Server\ReadGuestStateJob;
use App\Jobs\Server\StartMigratedGuestJob;
use App\Services\Nodes\GuestStateCache;
use App\Services\Servers\ServerSuspensionService;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/** What the lists and the API say about a server between two polls of its node. */
beforeEach(function () {
    [, , $this->server] = createServerModel();
    $this->server->refresh();
    $this->answers = function (string $status, array $task = []) {
        Http::swap(new Factory);
        fakeProxmox([
            '*/status/current' => Http::response(['data' => ['status' => $status, 'uptime' => 5, 'cpu' => 0, 'maxmem' => 1, 'mem' => 0]]),
            '*/tasks/*/status' => Http::response(taskStatusFixture($task)),
        ]);
    };
    $this->listed = fn () => app(GuestStateCache::class)->stateFor($this->server);
    app(GuestStateCache::class)->observe($this->server, PowerState::STOPPED);
});

it('is read again after a server is suspended, unsuspended or sent a power command', function (Closure $act) {
    Queue::fake();
    ($this->answers)('running');

    $act->call($this);

    Queue::assertPushed(ReadGuestStateJob::class, fn (ReadGuestStateJob $job) => $job->serverId === $this->server->id
        && $job->upid !== null
        && $job->delay === ReadGuestStateJob::DELAY_SECONDS);
})->with([
    'suspend' => [fn () => app(ServerSuspensionService::class)->toggle($this->server)],
    'unsuspend' => [function () {
        $this->server->update(['suspended_at' => now(), 'is_started_on_unsuspend' => true]);
        app(ServerSuspensionService::class)->toggle($this->server, SuspensionAction::UNSUSPEND);
    }],
    'power command' => [fn () => $this->actingAs(admin())
        ->postJson("/api/admin/servers/{$this->server->uuid}/power", ['command' => PowerCommand::START->value])
        ->assertNoContent()],
]);

it('is not read during a restart, when the guest is off for a moment', function () {
    Queue::fake();
    ($this->answers)('running');

    $this->actingAs(admin())
        ->postJson("/api/admin/servers/{$this->server->uuid}/power", ['command' => PowerCommand::RESTART->value])
        ->assertNoContent();

    Queue::assertNotPushed(ReadGuestStateJob::class);
});

it('waits for the task that starts the guest', function () {
    ($this->answers)('running', ['status' => 'running', 'exitstatus' => null]);
    $job = (new ReadGuestStateJob($this->server->id, 'UPID:start'))->withFakeQueueInteractions();

    app()->call([$job, 'handle']);

    $job->assertReleased();
    expect(($this->listed)())->toBe(PowerState::STOPPED);

    ($this->answers)('running');
    app()->call([new ReadGuestStateJob($this->server->id, 'UPID:start'), 'handle']);

    expect(($this->listed)())->toBe(PowerState::RUNNING);
});

it('leaves it to the next poll when the node does not answer', function () {
    fakeProxmox(['*' => Http::failedConnection()]);

    app()->call([new ReadGuestStateJob($this->server->id), 'handle']);

    expect(($this->listed)())->toBe(PowerState::STOPPED);
});

it('says that a moved server runs once it does', function () {
    ($this->answers)('running');
    $deployment = $this->server->deployments()->create([
        'type' => DeploymentType::MIGRATE,
        'status' => DeploymentStatus::RUNNING,
        'should_start_on_completion' => false,
        'requested_at' => now(),
    ]);
    $step = $deployment->addSteps([[
        'name' => 'start-vm',
        'status' => DeploymentStatus::PENDING,
        'progress_mode' => ProgressMode::INDETERMINATE,
    ]])[0];

    app()->call([new StartMigratedGuestJob($step), 'handle']);

    expect(($this->listed)())->toBe(PowerState::RUNNING);

    Queue::fake();
    $deployment->complete();

    Queue::assertPushed(ReadGuestStateJob::class);
});
