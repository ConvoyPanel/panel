<?php

use App\Enums\Audit\AuditEvent;
use App\Enums\Server\ServerLifecycle;
use App\Jobs\Server\CheckPendingChangesJob;
use App\Models\AuditLog;
use App\Services\Proxmox\Server\ProxmoxServerClient;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

const NEW_KEY = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIP1vFWsSen5FX4a/2p1vDsxDM6/D+YXymHqaMSsRdHcT me@laptop';

const FILE_READ_REFUSED = 'Agent error: Command guest-file-open has been disabled';

beforeEach(function (): void {
    Sleep::fake();
    [$this->user, $this->node, $this->server] = createServerModel();
    $this->server->update(['lifecycle' => ServerLifecycle::READY, 'pending_changes' => null]);
    $this->url = "/api/client/v1/servers/{$this->server->uuid}";
    $this->actingAs($this->user);
    $this->waiting = fn (): array => array_column($this->server->fresh()->pending_changes ?? [], 'change');
    // Whoever changes a setting hears of the guest's answers in this order.
    $this->running = fn (array $overrides = []) => fakeProxmox($overrides + [
        '*/status/current' => Http::response(['data' => serverStateFixture()]),
        '*/config' => Http::response(serverConfigFixture(['name' => 'old-name', 'ciuser' => 'admin'])),
        '*/agent/*' => Http::response(['data' => null, 'message' => 'QEMU guest agent is not running'], 500),
    ]);
    $this->state = function (array $state): void {
        Http::swap(new Factory);
        fakeProxmox(['*/status/current' => Http::response(['data' => serverStateFixture($state)])]);
        app()->forgetInstance(ProxmoxServerClient::class);
        app(ProxmoxServerClient::class)->setServer($this->server->fresh())->getState();
    };
});

it('lists a changed hostname until the server restarts', function (): void {
    ($this->running)();
    $this->travelTo(now()->startOfSecond());

    $this->postJson("{$this->url}/settings/rename", ['name' => 'web', 'hostname' => 'new-name'])->assertSuccessful();

    // The drive is made again, so a restart from inside the guest applies it as well.
    Http::assertSent(fn (Request $request) => $request->method() === 'PUT' && str_ends_with($request->url(), '/cloudinit'));

    $this->getJson($this->url)
        ->assertOk()
        ->assertJsonPath('data.pending_changes.0.change', 'hostname')
        ->assertJsonPath('data.pending_changes.0.changed_at', now()->toIso8601String());

    $event = AuditLog::query()->where('event', AuditEvent::SERVER_RESTART_PENDING)->sole();
    expect($event->properties->all())->toBe(['changes' => ['hostname']]);

    // Still the same process.
    $this->travel(5)->minutes();
    Bus::fake([CheckPendingChangesJob::class]);
    ($this->state)(['uptime' => 3900]);
    expect(($this->waiting)())->toBe(['hostname']);
    Bus::assertDispatched(CheckPendingChangesJob::class);

    ($this->state)(['uptime' => 60]);
    expect(($this->waiting)())->toBe([]);
});

it('forgets a hostname that was changed back', function (): void {
    ($this->running)();
    $this->server->update(['pending_changes' => [
        ['change' => 'hostname', 'changed_at' => now()->toJSON(), 'from' => 'new-name'],
    ]]);

    $this->postJson("{$this->url}/settings/rename", ['name' => 'web', 'hostname' => 'new-name'])->assertSuccessful();

    expect(($this->waiting)())->toBe([]);
});

it('lists nothing for a server that is off, or once it is', function (): void {
    ($this->running)(['*/status/current' => Http::response(['data' => serverStateFixture(['status' => 'stopped', 'uptime' => 0])])]);

    $this->postJson("{$this->url}/settings/rename", ['name' => 'web', 'hostname' => 'new-name'])->assertSuccessful();
    expect(($this->waiting)())->toBe([]);

    $this->server->update(['pending_changes' => [
        ['change' => 'memory', 'changed_at' => now()->toJSON(), 'from' => null],
    ]]);
    ($this->state)(['status' => 'stopped', 'uptime' => 0]);
    expect(($this->waiting)())->toBe([]);
});

it('saves a change even when the node can\'t say whether the server runs', function (): void {
    ($this->running)(['*/status/current' => Http::response(['data' => null, 'message' => 'no'], 500)]);

    $this->postJson("{$this->url}/settings/rename", ['name' => 'web', 'hostname' => 'new-name'])->assertSuccessful();

    expect(($this->waiting)())->toBe([]);
});

it('sets a password through the agent of a Linux server, for the account cloud-init sets up', function (array $config, array $agent, ?string $account): void {
    ($this->running)([
        '*/config' => Http::response(serverConfigFixture($config)),
        '*/agent/set-user-password' => Http::response(['data' => ['result' => (object) []]]),
        ...array_map(fn (array $answer) => Http::response(...$answer), $agent),
    ]);

    $this->withSession(confirmedSession())->putJson("{$this->url}/settings/auth", ['type' => 'password', 'password' => 'Correct-horse-9'])
        ->assertOk()
        ->assertJsonPath('data.is_applied', $account !== null);

    expect(($this->waiting)())->toBe($account === null ? ['password'] : []);

    if ($account === null) {
        Http::assertNotSent(fn (Request $request) => str_ends_with($request->url(), '/set-user-password'));
    } else {
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/set-user-password')
            && $request['username'] === $account);
    }

    // Cloud-init would set the old one again at the next boot.
    Http::assertSent(fn (Request $request) => $request->method() === 'PUT' && str_ends_with($request->url(), '/cloudinit'));
})->with([
    'the one in its config' => [['ciuser' => 'admin'], [], 'admin'],
    'the default of its image' => [[], ['*/agent/file-read*' => [['data' => ['content' => <<<'YAML'
        disable_root: true
        system_info:
           # This will affect which distro class gets used
           distro: debian
           default_user:
             # The account
             name: debian
             lock_passwd: True
           paths:
             name: not-this-one
        YAML]]]], 'debian'],
    'the default of an OS whose agent reads no files' => [[], [
        '*/agent/file-read*' => [['data' => null, 'message' => 'Agent error: Command guest-file-open has been disabled'], 500],
        '*/agent/get-osinfo' => [['data' => ['result' => ['id' => 'rocky']]]],
    ], 'rocky'],
    'one nobody can name' => [[], ['*/agent/file-read*' => [['data' => ['content' => 'users: []']]]], null],
]);

it('waits for a restart when the agent of a Linux server refuses the password', function (): void {
    ($this->running)([
        '*/agent/set-user-password' => Http::response(['data' => null, 'message' => 'Agent error: child process has failed'], 500),
    ]);

    $this->withSession(confirmedSession())->putJson("{$this->url}/settings/auth", ['type' => 'password', 'password' => 'Correct-horse-9'])
        ->assertOk()
        ->assertJsonPath('data.is_applied', false);

    expect(($this->waiting)())->toBe(['password']);
    // Neither the old nor the new one is kept.
    expect(json_encode($this->server->fresh()->pending_changes))->not->toContain('Correct');
});

it('adds an SSH key through the agent, as the account it is for', function (bool $works): void {
    ($this->running)($works ? [
        '*/agent/exec' => Http::response(['data' => ['pid' => 7]]),
        '*/agent/exec-status*' => Http::response(['data' => ['exited' => 1, 'exitcode' => 0]]),
    ] : []);

    $this->putJson("{$this->url}/settings/auth", ['type' => 'ssh_keys', 'ssh_keys' => NEW_KEY])
        ->assertOk()
        ->assertJsonPath('data.is_added_to_guest', $works);

    expect(($this->waiting)())->toBe($works ? [] : ['ssh_keys']);

    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/agent/exec')
        && $request['command'][0] === 'su'
        && end($request->data()['command']) === 'admin'
        && $request['input-data'] === NEW_KEY."\n");
})->with(['agent' => true, 'no agent' => false]);

it('lists what Proxmox keeps back until the VM starts again', function (): void {
    ($this->running)(['*/pending' => Http::response(['data' => [
        ['key' => 'memory', 'value' => '2048', 'pending' => '4096'],
        ['key' => 'cores', 'value' => 2, 'pending' => 4],
        ['key' => 'name', 'value' => 'web'],
    ]])]);

    $this->putJson("{$this->url}/settings/hardware/boot-order", ['boot_order' => ['scsi0']])->assertNoContent();

    expect(($this->waiting)())->toBe(['memory', 'cpu']);
});

it('sees a restart from inside the guest', function (): void {
    $this->server->update(['pending_changes' => [
        ['change' => 'password', 'changed_at' => now()->subMinutes(10)->toJSON(), 'from' => null],
        ['change' => 'memory', 'changed_at' => now()->subMinutes(10)->toJSON(), 'from' => null],
    ]]);

    ($this->running)(['*/agent/file-read*' => Http::response(['data' => ['content' => "700.31 2000.02\n"]])]);
    app()->call([new CheckPendingChangesJob($this->server->fresh()), 'handle']);
    expect(($this->waiting)())->toBe(['password', 'memory']);

    // The VM kept running, so its memory is still what it was.
    Http::swap(new Factory);
    ($this->running)(['*/agent/file-read*' => Http::response(['data' => ['content' => "42.10 80.02\n"]])]);
    app()->call([new CheckPendingChangesJob($this->server->fresh()), 'handle']);
    expect(($this->waiting)())->toBe(['memory']);
});

it('sees one in a guest whose agent reads no files but runs commands', function (): void {
    $this->server->update(['pending_changes' => [
        ['change' => 'password', 'changed_at' => now()->subMinutes(10)->toJSON(), 'from' => null],
    ]]);
    $answers = fn (string $uptime) => [
        '*/agent/file-read*' => Http::response(['data' => null, 'message' => FILE_READ_REFUSED], 500),
        '*/agent/exec' => Http::response(['data' => ['pid' => 7]]),
        '*/agent/exec-status*' => Http::response(['data' => ['exited' => 1, 'exitcode' => 0, 'out-data' => $uptime]]),
    ];

    ($this->running)($answers("700.31 2000.02\n"));
    app()->call([new CheckPendingChangesJob($this->server->fresh()), 'handle']);
    expect(($this->waiting)())->toBe(['password']);
    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/agent/exec')
        && $request['command'] === ['cat', '/proc/uptime']);

    Http::swap(new Factory);
    ($this->running)($answers("42.10 80.02\n"));
    app()->call([new CheckPendingChangesJob($this->server->fresh()), 'handle']);
    expect(($this->waiting)())->toBe([]);
});

it('takes a new hostname from a guest whose agent only says its name', function (string $from, string $hostname, string $guest, bool $isApplied): void {
    $this->server->update(['hostname' => $hostname, 'pending_changes' => [
        ['change' => 'hostname', 'changed_at' => now()->subMinutes(10)->toJSON(), 'from' => $from],
        ['change' => 'password', 'changed_at' => now()->subMinutes(10)->toJSON(), 'from' => null],
    ]]);
    ($this->running)([
        '*/agent/file-read*' => Http::response(['data' => null, 'message' => FILE_READ_REFUSED], 500),
        '*/agent/exec' => Http::response(['data' => null, 'message' => 'Agent error: Command guest-exec has been disabled'], 500),
        '*/agent/get-host-name' => Http::response(['data' => ['result' => ['host-name' => $guest]]]),
    ]);

    app()->call([new CheckPendingChangesJob($this->server->fresh()), 'handle']);

    // Nobody can tell whether it has the password.
    expect(($this->waiting)())->toBe($isApplied ? ['password'] : ['hostname', 'password']);
})->with([
    'the new one' => ['old', 'new', 'new', true],
    'the new one with its domain' => ['old', 'new', 'new.example.com', true],
    'the new one without its domain' => ['old.example.com', 'new.example.com', 'new', true],
    'the old one' => ['old', 'new', 'old', false],
    'one that is the same without its domain' => ['web.example.com', 'web.example.net', 'web', false],
    'one of which only the domain is new' => ['web.example.com', 'web.example.net', 'web.example.net', true],
]);

it('leaves a guest alone whose agent doesn\'t run', function (): void {
    $this->server->update(['pending_changes' => [
        ['change' => 'password', 'changed_at' => now()->subMinutes(10)->toJSON(), 'from' => null],
    ]]);
    ($this->running)();

    app()->call([new CheckPendingChangesJob($this->server->fresh()), 'handle']);

    expect(($this->waiting)())->toBe(['password']);
    Http::assertNotSent(fn (Request $request) => str_ends_with($request->url(), '/agent/exec'));
});

it('keeps the hardware a VM still waits for after it moved to another node', function (): void {
    $this->server->update(['pending_changes' => [
        ['change' => 'memory', 'changed_at' => now()->subMinutes(10)->toJSON(), 'from' => null],
    ]]);
    ($this->running)([
        '*/status/current' => Http::response(['data' => serverStateFixture(['uptime' => 30])]),
        '*/pending' => Http::response(['data' => [['key' => 'memory', 'value' => '2048', 'pending' => '4096']]]),
    ]);

    app(ProxmoxServerClient::class)->setServer($this->server->fresh())->getState();

    expect(($this->waiting)())->toBe(['memory']);
});

it('looks at every server that waits, for one nobody has open', function (): void {
    Bus::fake([CheckPendingChangesJob::class]);

    $this->artisan('servers:check-pending-changes')->assertSuccessful();
    Bus::assertNothingDispatched();

    $this->server->update(['pending_changes' => [
        ['change' => 'password', 'changed_at' => now()->toJSON(), 'from' => null],
    ]]);

    $this->artisan('servers:check-pending-changes')->assertSuccessful();
    Bus::assertDispatched(CheckPendingChangesJob::class);
});
