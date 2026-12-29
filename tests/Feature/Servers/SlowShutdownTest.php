<?php

use App\Enums\Audit\AuditEvent;
use App\Enums\Server\DeploymentStatus;
use App\Enums\Server\DeploymentType;
use App\Enums\Server\PowerCommand;
use App\Enums\Server\ServerLifecycle;
use App\Enums\Server\ServerPermission;
use App\Exceptions\Http\Server\PowerActionRefusedException;
use App\Exceptions\Service\Server\ServerStillRunningException;
use App\Jobs\Server\FinishPowerActionJob;
use App\Jobs\Server\StopVmJob;
use App\Models\AuditLog;
use App\Services\Servers\Power\ServerPowerLockService;
use App\Services\Servers\Power\ServerShutdown;
use App\Services\Servers\ServerSuspensionService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;

/** What a shutdown task ends with when its time is up, by how Proxmox asked the guest. */
const SHUTDOWN_TIMED_OUT = 'VM quit/powerdown failed - got timeout';
const AGENT_SHUTDOWN_TIMED_OUT = 'VM quit/powerdown failed';

dataset('timeouts', ['the power button' => [SHUTDOWN_TIMED_OUT], 'the guest agent' => [AGENT_SHUTDOWN_TIMED_OUT]]);

beforeEach(function (): void {
    Cache::flush();
    Sleep::fake();
    Queue::fake();
    $this->freezeSecond();

    [$this->owner, $this->node, $this->server] = createServerModel();
    $this->server->refresh();

    // The guest, and the task of the last power command, as Proxmox has them.
    $this->guest = ['status' => 'running', 'uptime' => 7200];
    $this->task = ['status' => 'running'];
    // How long it took, or null when the node doesn't say.
    $this->seconds = 303;
    $this->calls = [];
    $this->unreachable = false;
    $this->isLocked = false;

    fakeProxmox([
        '*/pending' => fn () => Http::response(['data' => []]),
        '*/config' => fn (Request $request) => $this->isLocked && $request->method() !== 'GET'
            ? Http::response("can't lock file '/var/lock/qemu-server/lock-100.conf' - got timeout", 500)
            : Http::response(serverConfigFixture()),
        '*/tasks/*/status' => fn () => Http::response(['data' => [
            'upid' => 'dummy-upid', 'node' => 'pve', 'pid' => 1, 'pstart' => 1, 'starttime' => 1700000000,
            'type' => 'qmreboot', 'id' => '100', 'user' => 'root@pam', ...$this->task,
        ]]),
        '*/tasks?*' => fn () => $this->seconds === null
            ? Http::response(['data' => null, 'message' => 'got timeout'], 500)
            : Http::response(['data' => [
                ['upid' => 'another-upid', 'node' => 'pve', 'starttime' => 1700000400, 'endtime' => 1700000401, 'type' => 'qmstart', 'id' => '100', 'user' => 'root@pam', 'status' => 'OK'],
                ['upid' => 'dummy-upid', 'node' => 'pve', 'starttime' => 1700000000, 'endtime' => 1700000000 + $this->seconds, 'type' => 'qmreboot', 'id' => '100', 'user' => 'root@pam', 'status' => $this->task['exitstatus'] ?? ''],
            ]]),
        '*/status/current' => fn () => Http::response(['data' => [
            'cpu' => 0, 'maxmem' => 1024, 'mem' => 0, ...$this->guest,
        ]]),
        '*/tasks/*' => function (Request $request) {
            // Every pattern that matches is asked, also when an earlier one answers.
            if ($request->method() === 'DELETE') {
                $this->calls[] = 'DELETE task';
            }

            return Http::response(['data' => null]);
        },
        '*/status/*' => function (Request $request) {
            if ($request->method() !== 'POST') {
                return null;
            }

            if ($this->unreachable) {
                return Http::response('', 596);
            }

            $this->calls[] = basename($request->url());

            return Http::response(['data' => 'dummy-upid']);
        },
    ]);

    $this->url = "/api/client/v1/servers/{$this->server->uuid}";
    $this->send = fn (string $command) => $this->actingAs($this->owner)->postJson("{$this->url}/power", ['command' => $command]);
    $this->state = fn () => $this->actingAs($this->owner)->getJson("{$this->url}/state")->assertOk();
    $this->finish = function () {
        $job = Queue::pushed(FinishPowerActionJob::class)->last()->withFakeQueueInteractions();
        app()->call([$job, 'handle']);

        return $job;
    };
});

it('gives the guest five minutes to shut down', function (string $command, int $seconds): void {
    ($this->send)($command)->assertNoContent();

    Http::assertSent(fn (Request $request) => str_contains($request->url(), '/status/') && $request->method() === 'POST'
        && $request['timeout'] === $seconds);
})->with([['shutdown', 300], ['restart', 300], ['start', 30], ['kill', 30]]);

it('says how long it has waited, by the clock of the panel', function (): void {
    ($this->send)('restart');
    $this->travel(45)->seconds();

    ($this->state)()->assertJsonPath('data.pending_power_action.waited_seconds', 45);

    // The lock of any other command is gone by now.
    $this->travel(240)->seconds();
    ($this->state)()->assertJsonPath('data.pending_power_action.command', 'restart');
});

it('cuts the power of a guest that is still shutting down', function (string $command): void {
    ($this->send)($command);

    ($this->send)('kill')->assertNoContent();

    expect($this->calls)->toBe([$command === 'restart' ? 'reboot' : $command, 'DELETE task', 'stop']);
    ($this->state)()->assertJsonPath('data.pending_power_action.command', 'kill');

    // It was forced off, so nothing starts it again.
    $this->guest = ['status' => 'stopped', 'uptime' => 0];
    $this->task = ['status' => 'stopped', 'exitstatus' => 'OK'];
    ($this->finish)();

    expect($this->calls)->toHaveCount(3);
})->with(['shutdown', 'restart']);

it('starts a server again after it forced the restart', function (): void {
    ($this->send)('restart');

    ($this->send)('reset')->assertNoContent();
    expect($this->calls)->toBe(['reboot', 'DELETE task', 'stop']);

    // Still going down.
    ($this->finish)()->assertReleased();
    expect($this->calls)->toHaveCount(3);

    $this->guest = ['status' => 'stopped', 'uptime' => 0];
    $this->task = ['status' => 'stopped', 'exitstatus' => 'OK'];
    ($this->state)()->assertJsonPath('data.pending_power_action.command', 'reset');
    ($this->finish)()->assertReleased();
    expect($this->calls)->toBe(['reboot', 'DELETE task', 'stop', 'start']);

    // Once is enough.
    ($this->finish)()->assertReleased();
    expect($this->calls)->toHaveCount(4);

    $this->travel(8)->seconds();
    $this->guest = ['status' => 'running', 'uptime' => 2];
    ($this->state)()->assertJsonPath('data.pending_power_action', null)
        ->assertJsonPath('data.last_power_action.command', 'reset')
        ->assertJsonPath('data.last_power_action.ok', true);
    ($this->finish)()->assertNotReleased();
});

it('says why a server did not come back from a forced restart', function (): void {
    ($this->send)('restart');
    ($this->send)('reset');
    $this->guest = ['status' => 'stopped', 'uptime' => 0];
    $this->task = ['status' => 'stopped', 'exitstatus' => 'OK'];
    ($this->finish)();

    $this->task = ['status' => 'stopped', 'exitstatus' => "storage 'nas' is not online"];

    ($this->state)()->assertJsonPath('data.pending_power_action', null)
        ->assertJsonPath('data.last_power_action.ok', false)
        ->assertJsonPath('data.last_power_action.exit_status', null)
        ->assertJsonPath('data.last_power_action.error_reason', 'The node reported an error.');
    // Proxmox's own words name the storage, so they are for staff.
    $this->actingAs(admin())->getJson("{$this->url}/state")
        ->assertJsonPath('data.last_power_action.exit_status', "storage 'nas' is not online");
    ($this->finish)()->assertNotReleased();
    expect($this->calls)->toHaveCount(4);
});

it('resets a guest that nothing is waiting for', function (): void {
    ($this->send)('reset')->assertNoContent();

    expect($this->calls)->toBe(['reset']);
    Queue::assertNotPushed(FinishPowerActionJob::class);
});

it('takes only a forced stop while a guest is shutting down', function (): void {
    ($this->send)('shutdown');

    ($this->send)('restart')->assertConflict()->assertJsonPath('code', 'power_action_in_progress');
    ($this->send)('start')->assertConflict();

    expect($this->calls)->toBe(['shutdown']);
});

it('asks for the permission to force a server off', function (): void {
    $friend = subuser($this->server, [ServerPermission::POWER_RESTART, ServerPermission::POWER_STOP]);
    ($this->send)('restart');

    $this->actingAs($friend)->postJson("{$this->url}/power", ['command' => 'reset'])->assertForbidden();
    $this->actingAs($friend)->postJson("{$this->url}/power", ['command' => 'kill'])->assertForbidden();
});

it('goes on waiting when the forced stop cannot be sent', function (): void {
    ($this->send)('restart');
    $this->unreachable = true;

    ($this->send)('kill')->assertServiceUnavailable();

    expect(app(ServerPowerLockService::class)->pending($this->server)->command)->toBe(PowerCommand::RESTART)
        ->and(app(ServerPowerLockService::class)->unfinishedRestart($this->server))->not->toBeNull();
});

it('starts a guest that shuts down after Proxmox stopped waiting for it', function (string $exit): void {
    ($this->send)('restart');
    Queue::assertPushed(FinishPowerActionJob::class, fn ($job) => $job->delay === 303);

    $this->travel(303)->seconds();
    $this->task = ['status' => 'stopped', 'exitstatus' => $exit];
    ($this->finish)()->assertReleased(10);

    ($this->state)()->assertJsonPath('data.pending_power_action', null)
        ->assertJsonPath('data.last_power_action.ok', false)
        ->assertJsonPath('data.last_power_action.timed_out', true)
        ->assertJsonPath('data.last_power_action.exit_status', null)
        ->assertJsonPath('data.last_power_action.error_reason', null);
    $entry = AuditLog::query()->where('event', AuditEvent::SERVER_POWER_SENT)->sole();
    expect($entry->properties->get('failed'))->toBeTrue()
        ->and($this->calls)->toBe(['reboot']);

    $this->travel(20)->minutes();
    $this->guest = ['status' => 'stopped', 'uptime' => 0];
    $this->task = ['status' => 'running'];
    ($this->finish)();

    expect($this->calls)->toBe(['reboot', 'start'])
        ->and($entry->fresh()->properties->has('failed'))->toBeFalse();
    ($this->finish)()->assertNotReleased();
})->with('timeouts');

it('takes a shutdown that ended with its time up for a timeout when the node does not say how long it took', function (string $exit, bool $timedOut): void {
    ($this->send)('shutdown');
    $this->seconds = null;

    $this->travel(303)->seconds();
    $this->task = ['status' => 'stopped', 'exitstatus' => $exit];

    ($this->state)()->assertJsonPath('data.last_power_action.timed_out', $timedOut);
})->with([
    'the power button' => [SHUTDOWN_TIMED_OUT, true],
    'the guest agent' => [AGENT_SHUTDOWN_TIMED_OUT, true],
    'another task had the guest' => ["can't lock file '/var/lock/qemu-server/lock-100.conf' - got timeout", false],
]);

it('keeps the reason of a restart that failed before its time was up', function (int $seenAfter, string $exit, string $reason): void {
    ($this->send)('restart');

    // Nobody may look before the five minutes are over, and then it's the time the task took.
    $this->seconds = 12;
    $this->travel($seenAfter)->seconds();
    $this->task = ['status' => 'stopped', 'exitstatus' => $exit];

    ($this->finish)()->assertNotReleased();

    ($this->state)()->assertJsonPath('data.last_power_action.ok', false)
        ->assertJsonPath('data.last_power_action.timed_out', false)
        ->assertJsonPath('data.last_power_action.exit_status', null)
        ->assertJsonPath('data.last_power_action.error_reason', $reason);
    $this->actingAs(admin())->getJson("{$this->url}/state")
        ->assertJsonPath('data.last_power_action.exit_status', $exit);

    // It was never shutting down, so whoever turns it off later means it.
    $this->guest = ['status' => 'stopped', 'uptime' => 0];
    ($this->finish)()->assertNotReleased();
    expect($this->calls)->toBe(['reboot']);
})->with([12, 303])->with([
    [AGENT_SHUTDOWN_TIMED_OUT, 'The node reported an error.'],
    ["can't lock file '/var/lock/qemu-server/lock-100.conf' - got timeout", 'The server was busy with another task on its node, such as a backup.'],
]);

it('leaves a guest off that was told something else after its restart', function (string $command): void {
    ($this->send)('restart');
    $this->travel(303)->seconds();
    $this->task = ['status' => 'stopped', 'exitstatus' => SHUTDOWN_TIMED_OUT];
    $restart = Queue::pushed(FinishPowerActionJob::class)->sole();
    ($this->finish)();

    $this->task = ['status' => 'running'];
    ($this->send)($command)->assertNoContent();
    $this->guest = ['status' => 'stopped', 'uptime' => 0];
    app()->call([$restart->withFakeQueueInteractions(), 'handle']);

    expect($this->calls)->not->toContain('start');
})->with(['shutdown', 'kill']);

it('does not start a guest again that came back and was shut down since', function (): void {
    ($this->send)('restart');
    $this->travel(20)->seconds();
    $this->task = ['status' => 'stopped', 'exitstatus' => 'OK'];
    $this->guest = ['status' => 'running', 'uptime' => 5];
    ($this->state)();

    $this->travel(283)->seconds();
    $this->guest = ['status' => 'stopped', 'uptime' => 0];
    ($this->finish)()->assertNotReleased();

    expect($this->calls)->toBe(['reboot']);
});

it('does not start a suspended server again', function (): void {
    ($this->send)('restart');
    $this->travel(303)->seconds();
    $this->task = ['status' => 'stopped', 'exitstatus' => SHUTDOWN_TIMED_OUT];
    ($this->finish)();
    $this->server->update(['suspended_at' => now()]);
    $this->guest = ['status' => 'stopped', 'uptime' => 0];

    ($this->finish)()->assertNotReleased();

    expect($this->calls)->toBe(['reboot']);
});

it('waits for the end of a move before it starts a server again', function (): void {
    ($this->send)('restart');
    $this->travel(303)->seconds();
    $this->task = ['status' => 'stopped', 'exitstatus' => SHUTDOWN_TIMED_OUT];
    ($this->finish)();
    $this->guest = ['status' => 'stopped', 'uptime' => 0];
    $this->server->update(['lifecycle' => ServerLifecycle::MIGRATING]);

    ($this->finish)()->assertReleased();
    expect($this->calls)->toBe(['reboot']);

    $this->server->update(['lifecycle' => ServerLifecycle::READY]);

    ($this->finish)();
    expect($this->calls)->toBe(['reboot', 'start']);
});

it('stops waiting for the guest of a server that is suspended', function (): void {
    ($this->send)('shutdown');

    app(ServerSuspensionService::class)->toggle($this->server);

    expect($this->calls)->toBe(['shutdown', 'DELETE task', 'stop'])
        ->and(app(ServerPowerLockService::class)->pending($this->server))->toBeNull();
});

it('stops waiting for the guest of a server that is deleted or rebuilt', function (): void {
    ($this->send)('shutdown');
    $step = $this->server->deployments()->create([
        'type' => DeploymentType::DELETE,
        'status' => DeploymentStatus::RUNNING,
        'should_start_on_completion' => false,
        'requested_at' => now(),
    ])
        ->steps()->create(['name' => 'stop-vm', 'status' => DeploymentStatus::PENDING]);

    app()->call([(new StopVmJob($step))->withFakeQueueInteractions(), 'handle']);

    expect($this->calls)->toBe(['shutdown', 'DELETE task', 'stop']);
});

it('says that the server is shutting down when Proxmox refuses a change for it', function (): void {
    ($this->send)('shutdown');
    $this->isLocked = true;
    $change = fn () => $this->actingAs($this->owner)->postJson("{$this->url}/settings/hardware/serial-console")
        ->assertConflict()
        ->assertJsonPath('code', 'server_locked');

    $change()->assertJsonPath('message', 'The server is still shutting down. Try again when it has.');

    app(ServerPowerLockService::class)->release($this->server);
    $change()->assertJsonPath('message', 'The server is busy with another task on its node, such as a backup. Try again when it finishes.');
});

it('shuts a server down for work that needs it off', function (): void {
    $shutdown = app(ServerShutdown::class);

    $shutdown->begin($this->server);
    $shutdown->begin($this->server);

    expect($this->calls)->toBe(['shutdown'])
        ->and($shutdown->isOff($this->server))->toBeFalse();

    // Its owner sees the wait and can force it.
    ($this->state)()->assertJsonPath('data.pending_power_action.command', 'shutdown');

    $this->guest = ['status' => 'stopped', 'uptime' => 0];
    $this->task = ['status' => 'stopped', 'exitstatus' => 'OK'];
    expect($shutdown->isOff($this->server))->toBeTrue();

    $shutdown->begin($this->server);
    expect($this->calls)->toBe(['shutdown']);
});

it('says that a server did not shut down for the work that needs it off', function (string $exit): void {
    $shutdown = app(ServerShutdown::class);
    $shutdown->begin($this->server);

    $this->travel(301)->seconds();
    $this->task = ['status' => 'stopped', 'exitstatus' => $exit];

    expect(fn () => $shutdown->isOff($this->server))
        ->toThrow(ServerStillRunningException::class, "The server didn't shut down within 5 minutes.");
})->with('timeouts');

it('says why a shutdown for that work failed before its time was up', function (): void {
    $shutdown = app(ServerShutdown::class);
    $shutdown->begin($this->server);

    $this->travel(12)->seconds();
    $this->task = ['status' => 'stopped', 'exitstatus' => AGENT_SHUTDOWN_TIMED_OUT];

    expect(fn () => $shutdown->isOff($this->server))
        ->toThrow(PowerActionRefusedException::class, 'Proxmox refused: VM quit/powerdown failed');
});
