<?php

use App\Enums\Audit\AuditEvent;
use App\Enums\Server\PowerCommand;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\Servers\Power\ServerPowerLockService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/** Reads of a running task's status that sending a power command makes. */
const POWER_REFUSAL_READS = 3;

beforeEach(function (): void {
    // The lock lives in the (array) cache, which persists across tests in a run;
    // start each case from a clean slate so ordering can't leak a held lock.
    Cache::flush();
    Sleep::fake();
});

/**
 * Fakes Proxmox with a task-status endpoint that walks the given statuses, one
 * per read, holding on the last — so a test can play out an action completing
 * the way the dashboard's polling would see it. 'running' means the task is
 * still working; 'stopped' means it has finished.
 *
 * The guest itself reads running all along, unless the first argument is a
 * callback that says otherwise.
 */
function fakeProxmoxTask(string|Closure ...$statuses): void
{
    $guest = $statuses[0] instanceof Closure ? array_shift($statuses) : fn () => [];

    // The power request itself watches the task for a refusal first, which sees it running.
    $reads = -POWER_REFUSAL_READS;

    fakeProxmox([
        '*/tasks/*/status' => function () use ($statuses, &$reads) {
            $status = $reads < 0 && $reads++ < 0 ? 'running' : $statuses[min($reads++, count($statuses) - 1)];

            return Http::response(['data' => [
                'upid' => 'UPID:pve:00001:00000001:00000001:qmreboot:100:root@pam:',
                'node' => 'pve',
                'pid' => 1,
                'pstart' => 1,
                'starttime' => 1700000000,
                'type' => 'qmreboot',
                'id' => '100',
                'user' => 'root@pam',
                'status' => $status,
                'exitstatus' => $status === 'stopped' ? 'OK' : null,
            ]], 200);
        },
        '*/status/current' => fn () => Http::response(['data' => [
            'status' => 'running',
            'uptime' => 60,
            'cpu' => 0,
            'maxmem' => 2147483648,
            'mem' => 0,
            ...$guest(),
        ]], 200),
    ]);
}

/**
 * Like fakeProxmoxTask, but the task finishes with the given non-OK exit string
 * — a Proxmox error such as a shutdown the guest refused — so a test can play
 * out an action that fails rather than one that succeeds.
 */
function fakeProxmoxTaskFailing(string $exit, string ...$statuses): void
{
    // The power request itself watches the task for a refusal first, which sees it running.
    $reads = -POWER_REFUSAL_READS;

    fakeProxmox([
        '*/tasks/*/status' => function () use ($exit, $statuses, &$reads) {
            $status = $reads < 0 && $reads++ < 0 ? 'running' : $statuses[min($reads++, count($statuses) - 1)];

            return Http::response(['data' => [
                'upid' => 'UPID:pve:00001:00000001:00000001:qmshutdown:100:root@pam:',
                'node' => 'pve',
                'pid' => 1,
                'pstart' => 1,
                'starttime' => 1700000000,
                'type' => 'qmshutdown',
                'id' => '100',
                'user' => 'root@pam',
                'status' => $status,
                'exitstatus' => $status === 'stopped' ? $exit : null,
            ]], 200);
        },
        '*/status/current' => Http::response(['data' => [
            'status' => 'running',
            'uptime' => 60,
            'cpu' => 0,
            'maxmem' => 2147483648,
            'mem' => 0,
        ]], 200),
    ]);
}

it('rejects a second power command while one is already in flight', function (): void {
    fakeProxmoxTask('running');

    [$_owner, $_, $server] = createServerModel();
    $admin = User::factory()->create(['is_root_admin' => true]);

    // First command claims the lock and reaches Proxmox.
    $this->actingAs($admin)
        ->postJson("/api/admin/servers/{$server->uuid}/power", ['command' => 'start'])
        ->assertNoContent();

    // Second, while the lock is held, is rejected with the curated 409 code and
    // never touches Proxmox.
    $this->actingAs($admin)
        ->postJson("/api/admin/servers/{$server->uuid}/power", ['command' => 'shutdown'])
        ->assertConflict()
        ->assertJsonPath('code', 'power_action_in_progress');

    // Exactly one power request went out (the first). The shutdown was blocked.
    expect(Http::recorded(fn ($request) => $request->method() === 'POST' && str_contains($request->url(), '/status/')))->toHaveCount(1);
});

it('accepts the next command once the one before has ended, without the state being read', function (string $url): void {
    fakeProxmoxTask('running', 'stopped');
    [$owner, , $server] = createServerModel();
    $this->actingAs(str_contains($url, '/admin/') ? admin() : $owner);
    $send = fn (string $command) => $this->postJson(sprintf($url, $server->uuid), ['command' => $command]);

    $send('start')->assertNoContent();

    // Its task still runs.
    $send('kill')->assertConflict()->assertJsonPath('code', 'power_action_in_progress');

    $send('kill')->assertNoContent();
    expect(app(ServerPowerLockService::class)->pending($server)->command)->toBe(PowerCommand::KILL);
})->with(['/api/admin/servers/%s/power', '/api/client/v1/servers/%s/power']);

it('marks the entry of a failed action that the next command found to have ended', function (): void {
    fakeProxmoxTaskFailing("command 'qm shutdown 100' failed: got timeout", 'stopped');
    [, , $server] = createServerModel();
    $this->actingAs(admin());

    $this->postJson("/api/admin/servers/{$server->uuid}/power", ['command' => 'shutdown'])->assertNoContent();
    $this->postJson("/api/admin/servers/{$server->uuid}/power", ['command' => 'start']);

    $entry = AuditLog::query()->where('event', AuditEvent::ADMIN_SERVER_POWER_SENT)->oldest('id')->first();
    expect($entry->properties->all())->toMatchArray(['command' => 'shutdown', 'failed' => true]);
});

it('refuses the next command during a restart until the guest runs again', function (): void {
    // Proxmox's task has ended, and the guest is off for a moment before it starts.
    $guest = ['status' => 'stopped', 'uptime' => 0];
    fakeProxmoxTask(function () use (&$guest) {
        return $guest;
    }, 'stopped');
    [, , $server] = createServerModel();
    $this->actingAs(admin());
    $send = fn (string $command) => $this->postJson("/api/admin/servers/{$server->uuid}/power", ['command' => $command]);

    $send('restart')->assertNoContent();
    $send('start')->assertConflict()->assertJsonPath('code', 'power_action_in_progress');

    $guest = ['status' => 'running', 'uptime' => 1];
    $send('shutdown')->assertNoContent();
});

it('surfaces the pending power action on the server state', function (): void {
    // Task still running, so the lock is held across the poll.
    fakeProxmoxTask('running');

    [$_owner, $_, $server] = createServerModel();
    $admin = User::factory()->create(['is_root_admin' => true]);

    // No action in flight yet.
    $this->actingAs($admin)
        ->getJson("/api/admin/servers/{$server->uuid}/state")
        ->assertOk()
        ->assertJsonPath('data.pending_power_action', null);

    $this->actingAs($admin)
        ->postJson("/api/admin/servers/{$server->uuid}/power", ['command' => 'start'])
        ->assertNoContent();

    // Now the state echoes which command is holding the lock.
    $this->actingAs($admin)
        ->getJson("/api/admin/servers/{$server->uuid}/state")
        ->assertOk()
        ->assertJsonPath('data.pending_power_action.command', 'start');
});

it('clears the pending action once the Proxmox task finishes', function (): void {
    // The task is still running on the first poll, finished on the next.
    fakeProxmoxTask('running', 'stopped');

    [$_owner, $_, $server] = createServerModel();
    $admin = User::factory()->create(['is_root_admin' => true]);

    $this->actingAs($admin)
        ->postJson("/api/admin/servers/{$server->uuid}/power", ['command' => 'kill'])
        ->assertNoContent();

    // Task still running, so the action is still pending and the UI keeps the
    // controls locked out.
    $this->actingAs($admin)
        ->getJson("/api/admin/servers/{$server->uuid}/state")
        ->assertOk()
        ->assertJsonPath('data.pending_power_action.command', 'kill');

    // Task finished: the lock is gone and the user can act again without waiting
    // out the TTL.
    $this->actingAs($admin)
        ->getJson("/api/admin/servers/{$server->uuid}/state")
        ->assertOk()
        ->assertJsonPath('data.pending_power_action', null);

    expect(app(ServerPowerLockService::class)->pending($server))->toBeNull();

    // And the next command is accepted rather than 409'd.
    $this->actingAs($admin)
        ->postJson("/api/admin/servers/{$server->uuid}/power", ['command' => 'start'])
        ->assertNoContent();
});

it('surfaces a successful outcome once the task finishes, tied to the action that ran', function (): void {
    fakeProxmoxTask('running', 'stopped');

    [$_owner, $_, $server] = createServerModel();
    $admin = User::factory()->create(['is_root_admin' => true]);

    $this->actingAs($admin)
        ->postJson("/api/admin/servers/{$server->uuid}/power", ['command' => 'start'])
        ->assertNoContent();

    // While running there is no result yet — just the pending action, whose
    // requestedAt the outcome must later carry so the UI can correlate them.
    $requestedAt = $this->actingAs($admin)
        ->getJson("/api/admin/servers/{$server->uuid}/state")
        ->assertJsonPath('data.last_power_action', null)
        ->json('data.pending_power_action.requested_at');

    // Task done: the outcome appears alongside the now-cleared pending action.
    $this->actingAs($admin)
        ->getJson("/api/admin/servers/{$server->uuid}/state")
        ->assertOk()
        ->assertJsonPath('data.pending_power_action', null)
        ->assertJsonPath('data.last_power_action.command', 'start')
        ->assertJsonPath('data.last_power_action.ok', true)
        ->assertJsonPath('data.last_power_action.exit_status', 'OK')
        ->assertJsonPath('data.last_power_action.requested_at', $requestedAt);
});

it('surfaces a failed outcome with the Proxmox exit string', function (): void {
    fakeProxmoxTaskFailing("command 'qm shutdown 100' failed: got timeout", 'running', 'stopped');

    [$_owner, $_, $server] = createServerModel();
    $admin = User::factory()->create(['is_root_admin' => true]);

    $this->actingAs($admin)
        ->postJson("/api/admin/servers/{$server->uuid}/power", ['command' => 'shutdown'])
        ->assertNoContent();

    // Running poll — still pending, no outcome.
    $this->actingAs($admin)
        ->getJson("/api/admin/servers/{$server->uuid}/state")
        ->assertJsonPath('data.pending_power_action.command', 'shutdown');

    // Finished-but-failed: the lock clears and the failure is reported with the
    // raw exit string for the UI to show as detail.
    $this->actingAs($admin)
        ->getJson("/api/admin/servers/{$server->uuid}/state")
        ->assertOk()
        ->assertJsonPath('data.pending_power_action', null)
        ->assertJsonPath('data.last_power_action.command', 'shutdown')
        ->assertJsonPath('data.last_power_action.ok', false)
        ->assertJsonPath('data.last_power_action.exit_status', "command 'qm shutdown 100' failed: got timeout");

    // The entry in Activity says so too. It was written when the command was sent.
    $entry = AuditLog::query()->where('event', AuditEvent::ADMIN_SERVER_POWER_SENT)->sole();
    expect($entry->properties->all())->toMatchArray(['failed' => true]);
});

it('clears a reboot as soon as its task finishes and the guest has started again', function (): void {
    // A reboot begins and ends on 'running', and a fast one is never seen off:
    // the guest's uptime is what tells the new start from the old one.
    fakeProxmoxTask(fn () => ['status' => 'running', 'uptime' => 2], 'running', 'stopped');

    [$_owner, $_, $server] = createServerModel();
    $admin = User::factory()->create(['is_root_admin' => true]);

    $this->actingAs($admin)
        ->postJson("/api/admin/servers/{$server->uuid}/power", ['command' => 'restart'])
        ->assertNoContent();

    // Task running — still pending.
    $this->actingAs($admin)
        ->getJson("/api/admin/servers/{$server->uuid}/state")
        ->assertJsonPath('data.pending_power_action.command', 'restart');

    // Task done — cleared, despite the guest reading 'running' throughout.
    $this->actingAs($admin)
        ->getJson("/api/admin/servers/{$server->uuid}/state")
        ->assertJsonPath('data.pending_power_action', null);
});

it('keeps a restart pending until the guest runs again', function (string $url): void {
    // Proxmox's task ends with the guest off, and the guest starts after that.
    $guest = ['status' => 'running', 'uptime' => 3600];
    fakeProxmoxTask(function () use (&$guest) {
        return $guest;
    }, 'stopped');
    [$owner, , $server] = createServerModel();
    $url = sprintf($url, $server->uuid);
    $this->actingAs(str_contains($url, '/admin/') ? admin() : $owner);
    $state = fn () => $this->getJson("{$url}/state")->assertOk();

    $this->postJson("{$url}/power", ['command' => 'restart'])->assertNoContent();

    // Still the guest from before: it has been up for an hour.
    $state()->assertJsonPath('data.pending_power_action.command', 'restart');

    $guest = ['status' => 'stopped', 'uptime' => 0];
    $state()->assertJsonPath('data.pending_power_action.command', 'restart')
        ->assertJsonPath('data.last_power_action', null);

    $guest = ['status' => 'running', 'uptime' => 1];
    $state()->assertJsonPath('data.pending_power_action', null)
        ->assertJsonPath('data.last_power_action.ok', true);
})->with(['/api/admin/servers/%s', '/api/client/v1/servers/%s']);

it('stops waiting for a guest that does not come back from a restart', function (): void {
    fakeProxmoxTask(fn () => ['status' => 'stopped', 'uptime' => 0], 'stopped');
    [, , $server] = createServerModel();
    $this->actingAs(admin())
        ->postJson("/api/admin/servers/{$server->uuid}/power", ['command' => 'restart'])
        ->assertNoContent();
    $state = fn () => $this->getJson("/api/admin/servers/{$server->uuid}/state")->assertOk();

    $state()->assertJsonPath('data.pending_power_action.command', 'restart');
    $this->travel(31)->seconds();

    $state()->assertJsonPath('data.pending_power_action', null);
});

it('keeps the lock in place when Proxmox cannot report on the task', function (): void {
    // The task-status probe fails (Proxmox unreachable, or the task has rotated
    // out of its log). The state read must not fail with it — the lock simply
    // stays until the TTL clears it.
    fakeProxmox([
        '*/tasks/*/status' => Http::response('gateway timeout', 504),
        // getState still needs the guest read to succeed; only the task probe
        // is broken here.
        '*/status/current' => Http::response(['data' => [
            'status' => 'running',
            'uptime' => 60,
            'cpu' => 0,
            'maxmem' => 2147483648,
            'mem' => 0,
        ]], 200),
    ]);

    [$_owner, $_, $server] = createServerModel();
    $admin = User::factory()->create(['is_root_admin' => true]);

    $this->actingAs($admin)
        ->postJson("/api/admin/servers/{$server->uuid}/power", ['command' => 'shutdown'])
        ->assertNoContent();

    $this->actingAs($admin)
        ->getJson("/api/admin/servers/{$server->uuid}/state")
        ->assertOk()
        ->assertJsonPath('data.pending_power_action.command', 'shutdown');
});

it('lets a different server be powered while another holds its lock', function (): void {
    fakeProxmox();

    [$_owner, $_, $serverA] = createServerModel();
    [$_owner2, $_, $serverB] = createServerModel();
    $admin = User::factory()->create(['is_root_admin' => true]);

    // Lock is per-server, so B is unaffected by A's in-flight action.
    $this->actingAs($admin)
        ->postJson("/api/admin/servers/{$serverA->uuid}/power", ['command' => 'start'])
        ->assertNoContent();

    $this->actingAs($admin)
        ->postJson("/api/admin/servers/{$serverB->uuid}/power", ['command' => 'start'])
        ->assertNoContent();

    expect(Http::recorded(fn ($request) => str_contains($request->url(), '/status/start')))->toHaveCount(2);

    expect(app(ServerPowerLockService::class)->pending($serverA))->not->toBeNull();
    expect(app(ServerPowerLockService::class)->pending($serverB))->not->toBeNull();
});

it('says why when Proxmox refuses the command right away', function (string $exit, string $code, string $message, ?string $forCustomers): void {
    fakeProxmox(['*/tasks/*/status' => Http::response(taskStatusFixture(['exitstatus' => $exit]))]);
    [, , $server] = createServerModel();

    $this->actingAs(admin())
        ->postJson("/api/admin/servers/{$server->uuid}/power", ['command' => 'shutdown'])
        ->assertConflict()
        ->assertJsonPath('code', $code)
        ->assertJsonPath('message', $message);

    // Nothing is in flight, so the controls aren't locked.
    expect(app(ServerPowerLockService::class)->pending($server))->toBeNull();

    $this->actingAs($server->user)
        ->postJson("/api/client/v1/servers/{$server->uuid}/power", ['command' => 'shutdown'])
        ->assertConflict()
        ->assertJsonPath('code', $code)
        ->assertJsonPath('message', $forCustomers ?? $message);
})->with([
    'locked by a backup' => [
        'VM is locked (backup)',
        'server_locked',
        'The server is busy with another task on its node, such as a backup. Try again when it finishes.',
        null,
    ],
    'no VM' => [
        "Configuration file 'nodes/pve/qemu-server/100.conf' does not exist",
        'guest_missing',
        "This server's virtual machine isn't on its node. An administrator has to restore it from a backup or delete the server.",
        null,
    ],
    'no VM, in the words of a stop' => [
        "unable to find configuration file for VM 100 on node 'pve'",
        'guest_missing',
        "This server's virtual machine isn't on its node. An administrator has to restore it from a backup or delete the server.",
        null,
    ],
    'anything else' => [
        'start failed: no bootable device',
        'power_action_refused',
        'Proxmox refused: start failed: no bootable device',
        'The node reported an error.',
    ],
]);

it('refuses to start a suspended server, and still stops one', function (): void {
    fakeProxmox();
    [, , $server] = createServerModel();
    $server->update(['suspended_at' => now()]);

    foreach (['start', 'restart'] as $command) {
        $this->actingAs(admin())
            ->postJson("/api/admin/servers/{$server->uuid}/power", ['command' => $command])
            ->assertConflict()
            ->assertJsonPath('code', 'server_suspended');
    }

    Http::assertNothingSent();

    $this->actingAs(admin())
        ->postJson("/api/admin/servers/{$server->uuid}/power", ['command' => 'kill'])
        ->assertNoContent();
});
