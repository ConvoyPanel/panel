<?php

use App\Enums\Server\DeploymentStatus;
use App\Enums\Server\DeploymentType;
use App\Enums\Server\PowerCommand;
use App\Enums\Server\ProgressMode;
use App\Enums\Server\ServerLifecycle;
use App\Enums\Server\SuspensionAction;
use App\Exceptions\Http\Server\ServerUnavailableException;
use App\Jobs\Server\SendPowerCommandJob;
use App\Models\Deployment;
use App\Services\Nodes\NodeStatusPollService;
use App\Services\Servers\ServerSuspensionService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    Cache::flush();
    [, $this->node, $this->server] = createServerModel();
    $this->server->refresh();
    $this->suspend = fn () => app(ServerSuspensionService::class)->toggle($this->server);
    $this->unsuspend = fn () => app(ServerSuspensionService::class)->toggle($this->server, SuspensionAction::UNSUSPEND);
});

/** The power commands sent, such as `stop`, in order. */
function sentPowerCommands(): array
{
    return Http::recorded(fn (Request $request) => $request->method() === 'POST' && str_contains($request->url(), '/status/'))
        ->map(fn (array $pair) => basename($pair[0]->url()))
        ->values()
        ->all();
}

function guestIs(string $status): array
{
    return ['*/status/current' => Http::response(['data' => [
        'status' => $status, 'uptime' => 0, 'cpu' => 0, 'maxmem' => 1024, 'mem' => 0,
    ]])];
}

it('starts the server again after a suspension only if it was running before', function (string $before, array $commands): void {
    fakeProxmox(guestIs($before));

    ($this->suspend)();
    ($this->unsuspend)();

    expect(sentPowerCommands())->toBe($commands)
        ->and($this->server->fresh()->is_started_on_unsuspend)->toBeNull();
})->with([
    'running' => ['running', ['stop', 'start']],
    'stopped' => ['stopped', ['stop']],
]);

it('starts a server that was suspended before this was recorded', function (): void {
    fakeProxmox();
    $this->server->update(['suspended_at' => now()]);

    ($this->unsuspend)();

    expect(sentPowerCommands())->toBe(['start']);
});

it('keeps a server suspended that would have to start in the middle of a move', function (): void {
    fakeProxmox();
    $this->server->update([
        'lifecycle' => ServerLifecycle::MIGRATING, 'suspended_at' => now(), 'is_started_on_unsuspend' => true,
    ]);

    expect(fn () => ($this->unsuspend)())->toThrow(ServerUnavailableException::class, 'being migrated');

    expect(sentPowerCommands())->toBe([])
        ->and($this->server->fresh())
        ->isSuspended()->toBeTrue()
        ->is_started_on_unsuspend->toBeTrue();
});

it('lifts the suspension of a server in the middle of a move that stays off', function (): void {
    fakeProxmox();
    $this->server->update([
        'lifecycle' => ServerLifecycle::MIGRATING, 'suspended_at' => now(), 'is_started_on_unsuspend' => false,
    ]);

    ($this->unsuspend)();

    expect(sentPowerCommands())->toBe([])->and($this->server->fresh()->isSuspended())->toBeFalse();
});

it('starts nothing where an install or a deletion failed, or something else is done to the server', function (ServerLifecycle $lifecycle): void {
    fakeProxmox();
    $this->server->update(['lifecycle' => $lifecycle, 'suspended_at' => now(), 'is_started_on_unsuspend' => true]);

    ($this->unsuspend)();

    expect(sentPowerCommands())->toBe([])->and($this->server->fresh()->isSuspended())->toBeFalse();
})->with([
    ServerLifecycle::DEFERRED_OS_SELECTION, ServerLifecycle::INSTALLING, ServerLifecycle::INSTALL_FAILED,
    ServerLifecycle::RESTORING_BACKUP, ServerLifecycle::DELETING, ServerLifecycle::DELETION_FAILED,
]);

it('leaves the guest off when its install finishes during a suspension, and starts it after', function (): void {
    fakeProxmox(guestIs('stopped'));
    $this->server->update(['lifecycle' => ServerLifecycle::INSTALLING]);
    ($this->suspend)();

    $deployment = Deployment::create([
        'server_id' => $this->server->id,
        'type' => DeploymentType::INSTALL,
        'status' => DeploymentStatus::RUNNING,
        'should_start_on_completion' => true,
        'requested_at' => now(),
    ]);
    $step = $deployment->addSteps([[
        'name' => 'start-vm',
        'status' => DeploymentStatus::PENDING,
        'progress_mode' => ProgressMode::INDETERMINATE,
    ]])[0];
    app()->call([new SendPowerCommandJob($step, PowerCommand::START), 'handle']);

    expect(sentPowerCommands())->toBe([])
        ->and($step->fresh()->status)->toBe(DeploymentStatus::COMPLETED);

    $this->server->refresh()->update(['lifecycle' => ServerLifecycle::READY]);
    ($this->unsuspend)();

    expect(sentPowerCommands())->toBe(['start']);
});

/*
 * Proxmox accepts a stop for a guest a backup has locked and then refuses it, and a backup of a
 * stopped guest or an install that was under way can start it after the stop.
 */
it('stops a suspended server that a node poll finds running', function (array $guest, bool $isSuspended, array $commands): void {
    $this->server->update(['suspended_at' => $isSuspended ? now() : null]);
    fakeProxmox([
        '*/cluster/status' => Http::response(['data' => [['type' => 'node', 'name' => $this->node->name, 'local' => 1, 'online' => 1]]]),
        '*/status/current' => Http::response(['data' => ['status' => 'running', 'uptime' => 10, 'cpu' => 0.1, 'maxmem' => 2048, 'mem' => 1024]]),
        '*/cluster/resources' => Http::response(['data' => [
            ['type' => 'node', 'id' => "node/{$this->node->name}", 'node' => $this->node->name, 'status' => 'online'],
            [
                'type' => 'qemu',
                'id' => "qemu/{$this->server->vmid}",
                'name' => 'guest',
                'vmid' => $this->server->vmid,
                'node' => $this->node->name,
                'maxcpu' => 2, 'cpu' => 0.1, 'maxmem' => 2048, 'mem' => 1024, 'maxdisk' => 100, 'disk' => 50, 'uptime' => 10,
                ...$guest,
            ],
        ]]),
    ]);

    app(NodeStatusPollService::class)->handle($this->node);

    expect(sentPowerCommands())->toBe($commands);
})->with([
    'running' => [['status' => 'running'], true, ['stop']],
    'running under a backup, which refuses the stop' => [['status' => 'running', 'lock' => 'backup'], true, []],
    'stopped' => [['status' => 'stopped'], true, []],
    'running and not suspended' => [['status' => 'running'], false, []],
]);
