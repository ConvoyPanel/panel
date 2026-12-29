<?php

use App\Enums\Api\ApiKeyType;
use App\Enums\Server\PowerCommand;
use App\Enums\Server\ServerLifecycle;
use App\Models\Backup;
use App\Services\Api\CreateApplicationTokenService;
use App\Services\Proxmox\Server\ProxmoxPowerClient;
use App\Services\Servers\Power\ServerPowerLockService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/** The parameters Proxmox VE takes for a power command. It refuses a request with any other. */
function powerParameters(string $path): array
{
    static $endpoints = null;
    $endpoints ??= collect(json_decode(file_get_contents(base_path('docs/pve-api/endpoints.json')), true))->keyBy('id');

    return array_column($endpoints["POST /nodes/{node}/qemu/{vmid}/status/{$path}"]['requestParameters'], 'name');
}

it('sends a power command with the parameters Proxmox takes for it', function (Closure $send, string $path, array $body) {
    fakeProxmox();
    [, , $server] = createServerModel();

    $send(app(ProxmoxPowerClient::class)->setServer($server));

    $request = Http::recorded(fn (Request $request): bool => $request->method() === 'POST')->sole()[0];

    expect($request->url())->toEndWith("/qemu/{$server->vmid}/status/{$path}")
        ->and($request->data())->toBe($body)
        // Without any, the body is a JSON list, which Proxmox can't read.
        ->and($request->body())->toStartWith('{')
        ->and(array_diff(array_keys($body), powerParameters($path)))->toBe([]);
})->with([
    'start' => [fn (ProxmoxPowerClient $client): ?string => $client->send(PowerCommand::START), 'start', ['timeout' => 30]],
    'restart' => [fn (ProxmoxPowerClient $client): ?string => $client->send(PowerCommand::RESTART), 'reboot', ['timeout' => 300]],
    'shutdown' => [fn (ProxmoxPowerClient $client): ?string => $client->send(PowerCommand::SHUTDOWN), 'shutdown', ['timeout' => 300]],
    'kill' => [fn (ProxmoxPowerClient $client): ?string => $client->send(PowerCommand::KILL), 'stop', ['timeout' => 30]],
    'reset' => [fn (ProxmoxPowerClient $client): ?string => $client->send(PowerCommand::RESET), 'reset', ['skiplock' => false]],
    'suspend' => [fn (ProxmoxPowerClient $client): ?string => $client->send(PowerCommand::SUSPEND), 'suspend', ['skiplock' => false]],
    'resume' => [fn (ProxmoxPowerClient $client): ?string => $client->send(PowerCommand::RESUME), 'resume', ['skiplock' => false]],
    'a shutdown that ends in a stop' => [fn (ProxmoxPowerClient $client): ?string => $client->shutDownOrKill(120), 'shutdown', ['timeout' => 120, 'forceStop' => true]],
]);

/**
 * Who sends a command, as what sends it for the test.
 *
 * @return array<string, Closure>
 */
function powerSenders(object $test): array
{
    $admin = admin();
    $application = app(CreateApplicationTokenService::class)->handle($admin, 'billing', ['*'])->plainTextToken;
    $account = $test->server->user->createToken('cli', ApiKeyType::ACCOUNT, ['servers:*'])->plainTextToken;
    $uuid = $test->server->uuid;

    $token = function (string $token, string $url) use ($test) {
        return function (PowerCommand $command) use ($test, $token, $url) {
            auth()->forgetGuards();

            return $test->withToken($token)->postJson($url, ['command' => $command->value]);
        };
    };
    $session = function ($user, string $url) use ($test) {
        return function (PowerCommand $command) use ($test, $user, $url) {
            auth()->forgetGuards();

            return $test->withoutToken()->actingAs($user)->postJson($url, ['command' => $command->value]);
        };
    };

    return [
        'customer' => $session($test->server->user, "/api/client/v1/servers/{$uuid}/power"),
        'account token' => $token($account, "/api/client/v1/servers/{$uuid}/power"),
        'admin' => $session($admin, "/api/admin/servers/{$uuid}/power"),
        'application token' => $token($application, "/api/application/v1/servers/{$uuid}/power"),
    ];
}

it('takes only the commands that are safe at a server\'s stage', function (ServerLifecycle $lifecycle, array $allowed, ?string $code, ?array $forCustomers = null) {
    fakeProxmox();
    [, , $this->server] = createServerModel();
    $senders = powerSenders($this);
    $this->server->update(['lifecycle' => $lifecycle]);

    foreach ($senders as $sender => $send) {
        $takes = in_array($sender, ['customer', 'account token'], true) ? $forCustomers ?? $allowed : $allowed;

        foreach (PowerCommand::cases() as $command) {
            $before = Http::recorded(fn (Request $request): bool => $request->method() !== 'GET')->count();
            $response = $send($command);
            $sent = Http::recorded(fn (Request $request): bool => $request->method() !== 'GET')->count() - $before;
            $is = "{$command->value} by {$sender} while {$lifecycle->value}";

            if (in_array($command, $takes, true)) {
                expect($response->status())->toBe(204, $is)->and($sent)->toBe(1, $is);
            } else {
                expect($response->status())->toBe(409, $is)
                    ->and($response->json('code'))->toBe($code, $is)
                    ->and($sent)->toBe(0, $is);
            }

            app(ServerPowerLockService::class)->release($this->server);
            app(ServerPowerLockService::class)->forgetRestart($this->server);
        }
    }

    expect($this->server->fresh()->lifecycle)->toBe($lifecycle);
})->with([
    'ready' => [ServerLifecycle::READY, PowerCommand::cases(), null],
    'migration failed' => [ServerLifecycle::MIGRATION_FAILED, PowerCommand::cases(), null],
    'waiting for an image' => [ServerLifecycle::DEFERRED_OS_SELECTION, [], 'guest_missing'],
    'installing' => [ServerLifecycle::INSTALLING, [], 'server_busy'],
    'install failed' => [ServerLifecycle::INSTALL_FAILED, [PowerCommand::SHUTDOWN, PowerCommand::KILL], 'server_busy', []],
    'restoring a backup' => [ServerLifecycle::RESTORING_BACKUP, [PowerCommand::KILL], 'server_busy'],
    'migrating' => [ServerLifecycle::MIGRATING, [], 'server_busy'],
    'deleting' => [ServerLifecycle::DELETING, [], 'server_busy'],
    'deletion failed' => [ServerLifecycle::DELETION_FAILED, [], 'server_busy'],
]);

it('only stops a server that has the network of the node it was moved from', function (ServerLifecycle $lifecycle) {
    fakeProxmox();
    [, , $this->server] = createServerModel();
    $senders = powerSenders($this);
    $this->server->update([
        'lifecycle' => $lifecycle,
        'pending_network' => ['deployment_id' => 1, 'changes_addresses' => true, 'starts_on_boot' => false],
    ]);

    foreach ($senders as $sender => $send) {
        foreach (PowerCommand::cases() as $command) {
            $response = $send($command);
            $is = "{$command->value} by {$sender}";

            if (in_array($command, [PowerCommand::SHUTDOWN, PowerCommand::KILL, PowerCommand::SUSPEND], true)) {
                expect($response->status())->toBe(204, $is);
            } else {
                expect($response->status())->toBe(409, $is)
                    ->and($response->json('code'))->toBe('network_pending', $is)
                    // A customer has no page to finish the move on.
                    ->and($response->json('message'))->toBe(in_array($sender, ['customer', 'account token'], true)
                        ? "This server can't be started right now. Contact your provider."
                        : "Convoy couldn't write this server's network settings after it was moved, so it can't be started. An administrator can try again on the server's page.", $is);
            }

            app(ServerPowerLockService::class)->release($this->server);
        }
    }
})->with([ServerLifecycle::READY, ServerLifecycle::MIGRATION_FAILED]);

it('says that a server without a VM waits for its image', function () {
    fakeProxmox(['*/status/current' => Http::response(['data' => null, 'message' => "Configuration file 'nodes/pve/qemu-server/100.conf' does not exist"], 500)]);
    [, , $server] = createServerModel();
    $server->update(['lifecycle' => ServerLifecycle::DEFERRED_OS_SELECTION]);
    $message = 'This server has no operating system yet. Choose an image for it first.';

    $this->actingAs(admin())->getJson("/api/admin/servers/{$server->uuid}/state")
        ->assertConflict()->assertJsonPath('code', 'guest_missing')->assertJsonPath('message', $message);
    $this->actingAs($server->user)->getJson("/api/client/v1/servers/{$server->uuid}/state")
        ->assertConflict()->assertJsonPath('code', 'guest_missing')->assertJsonPath('message', $message);
});

it('refuses to pause or resume a server during its backup, which Proxmox would do', function (bool $hasBackup, ?string $lock) {
    fakeProxmox(['*/status/current' => Http::response(['data' => serverStateFixture(array_filter(['lock' => $lock]))])]);
    [, , $this->server] = createServerModel();
    if ($hasBackup) {
        Backup::factory()->for($this->server)->create(['storage_id' => $this->server->storage_id, 'completed_at' => null]);
    }

    foreach (powerSenders($this) as $sender => $send) {
        foreach ([PowerCommand::SUSPEND, PowerCommand::RESUME] as $command) {
            $response = $send($command);

            expect($response->status())->toBe(409, "{$command->value} by {$sender}")
                ->and($response->json('code'))->toBe('server_locked')
                ->and($response->json('message'))->toBe('The server is busy with another task on its node, such as a backup. Try again when it finishes.')
                ->and(app(ServerPowerLockService::class)->pending($this->server))->toBeNull();
        }
    }

    Http::assertNotSent(fn (Request $request): bool => $request->method() !== 'GET');
})->with([
    'one that Convoy made' => [true, null],
    'one from Proxmox' => [false, 'backup'],
]);

/** A guest that is paused until it's resumed, and what it is then. */
function fakePausedGuest(string $qemuStatus, string $afterResume = 'running'): void
{
    $now = $qemuStatus;

    fakeProxmox([
        '*/status/resume' => function () use (&$now, $afterResume) {
            $now = $afterResume;

            return Http::response(['data' => 'dummy-upid']);
        },
        '*/status/current' => function () use (&$now) {
            return Http::response(['data' => serverStateFixture(['qmpstatus' => $now])]);
        },
    ]);
}

it('resumes a paused server once its backup is over', function () {
    fakePausedGuest('paused');
    [, , $server] = createServerModel();
    Backup::factory()->for($server)->create(['storage_id' => $server->storage_id]);

    $this->actingAs($server->user)
        ->postJson("/api/client/v1/servers/{$server->uuid}/power", ['command' => 'resume'])
        ->assertNoContent();

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/status/resume'));
});

it('starts a server that is off during its backup', function () {
    fakeProxmox(['*/status/current' => Http::response(['data' => serverStateFixture(['qmpstatus' => 'prelaunch', 'lock' => 'backup'])])]);
    [, , $server] = createServerModel();
    Backup::factory()->for($server)->create(['storage_id' => $server->storage_id, 'completed_at' => null]);

    $this->actingAs($server->user)
        ->postJson("/api/client/v1/servers/{$server->uuid}/power", ['command' => 'start'])
        ->assertNoContent();
});

it('says that a paused server cannot shut down', function (string $command, string $path) {
    fakeProxmox(["*/status/{$path}" => Http::response(['data' => null, 'message' => "VM is paused - cannot shutdown\n"], 500)]);
    [, , $server] = createServerModel();

    $this->actingAs($server->user)
        ->postJson("/api/client/v1/servers/{$server->uuid}/power", ['command' => $command])
        ->assertConflict()
        ->assertJsonPath('code', 'server_paused')
        ->assertJsonPath('message', 'The server is paused. Resume it, or force it off.');

    expect(app(ServerPowerLockService::class)->pending($server))->toBeNull();
})->with([['shutdown', 'shutdown'], ['restart', 'reboot']]);

it('sends no shutdown to a paused server, which would get it once it is resumed', function (string $qemuStatus, PowerCommand $command) {
    fakePausedGuest($qemuStatus);
    [, , $this->server] = createServerModel();

    foreach (powerSenders($this) as $sender => $send) {
        $response = $send($command);

        expect($response->status())->toBe(409, $sender)
            ->and($response->json('code'))->toBe('server_paused')
            ->and(app(ServerPowerLockService::class)->pending($this->server))->toBeNull();
    }

    Http::assertNotSent(fn (Request $request): bool => $request->method() !== 'GET');
})->with(['paused', 'io-error', 'suspended'])->with([PowerCommand::SHUTDOWN, PowerCommand::RESTART]);

it('says when a server pauses again right after it was resumed', function () {
    fakePausedGuest('io-error', afterResume: 'io-error');
    [, , $this->server] = createServerModel();

    foreach (powerSenders($this) as $sender => $send) {
        $response = $send(PowerCommand::RESUME);

        expect($response->status())->toBe(409, $sender)
            ->and($response->json('code'))->toBe('server_paused')
            ->and($response->json('message'))->toBe(in_array($sender, ['customer', 'account token'], true)
                ? "The server couldn't be resumed. Contact your provider."
                : 'The server paused again right after it was resumed. Its storage is probably full.', $sender)
            // Force off is taken at once.
            ->and(app(ServerPowerLockService::class)->pending($this->server))->toBeNull();
    }
});

it('takes a resume whose result the node cannot say', function () {
    $isResumed = false;
    fakeProxmox([
        '*/status/resume' => function () use (&$isResumed) {
            $isResumed = true;

            return Http::response(['data' => 'dummy-upid']);
        },
        '*/status/current' => function () use (&$isResumed) {
            return $isResumed ? Http::response([], 595) : Http::response(['data' => serverStateFixture(['qmpstatus' => 'paused'])]);
        },
    ]);
    [, , $server] = createServerModel();

    $this->actingAs(admin())
        ->postJson("/api/admin/servers/{$server->uuid}/power", ['command' => 'resume'])
        ->assertNoContent();
});

it('says why there is no VM to stop after a failed install', function (string $command) {
    fakeProxmox([
        '*/status/current' => Http::response(['data' => null, 'message' => "Configuration file 'nodes/pve/qemu-server/100.conf' does not exist\n"], 500),
        '*/tasks/*/status' => Http::response(taskStatusFixture([
            'exitstatus' => "unable to find configuration file for VM 100 on node 'pve'",
        ])),
    ]);
    [, , $server] = createServerModel();
    $server->update(['lifecycle' => ServerLifecycle::INSTALL_FAILED]);

    $this->actingAs(admin())
        ->postJson("/api/admin/servers/{$server->uuid}/power", ['command' => $command])
        ->assertConflict()
        ->assertJsonPath('code', 'guest_missing')
        ->assertJsonPath('message', "This server's installation failed, so it has no virtual machine. Install it again first.");
})->with(['shutdown', 'kill']);
