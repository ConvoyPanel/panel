<?php

use App\Enums\Node\NodeStatus;
use App\Enums\Server\ServerFlagReason;
use App\Enums\Server\UncheckedGuest;
use App\Exceptions\Http\Server\GuestIdentityException;
use App\Exceptions\Proxmox\RequestException;
use App\Jobs\Node\ReconcileFirewallPoliciesJob;
use App\Jobs\Server\PrepareWindowsGuestJob;
use App\Jobs\Server\SyncNetworkSettingsJob;
use App\Jobs\Server\SyncServerFirewallPoliciesJob;
use App\Jobs\Server\SyncServerProxmoxTagsJob;
use App\Jobs\Server\SyncServerRateLimitJob;
use App\Models\Address;
use App\Models\AddressBlock;
use App\Models\Backup;
use App\Models\FirewallPolicy;
use App\Models\ImageVersion;
use App\Models\Node;
use App\Models\Server;
use App\Models\Storage;
use App\Services\Anchor\AnchorMigrationClient;
use App\Services\Nodes\ServerUsagesSyncService;
use App\Services\Proxmox\ProxmoxClient;
use App\Services\Proxmox\Server\ProxmoxConfigClient;
use App\Services\Proxmox\Server\ProxmoxFirewallClient;
use App\Services\Proxmox\Server\ProxmoxMigrationClient;
use App\Services\Proxmox\Server\ProxmoxPowerClient;
use App\Services\Servers\RecognizedGuests;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Pipeline\Pipeline;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use IPLib\Address\IPv4;
use IPLib\Range\RangeInterface;
use IPLib\Range\Single;
use Symfony\Component\Finder\Finder;

/*
 * Nothing the panel sends for a server may reach a VM that isn't the server's, whichever client
 * sends it and whoever asked for it.
 */

const SOMEBODY_ELSES = 'ffffffff-0000-4000-8000-000000000009';

beforeEach(function () {
    [$this->user, $this->node, $this->server] = createServerModel();
    $this->node->forceFill(['status' => NodeStatus::ONLINE, 'status_checked_at' => now()])->save();
    $this->server->refresh();
    $this->admin = admin();
});

/** Answers with a VM of the given UUID at the server's VMID. Called again, it replaces the answers. */
function guestWith(string $uuid, array $overrides = []): void
{
    Http::swap(new Factory);
    app(RecognizedGuests::class)->forget(test()->server);

    $config = serverConfigFixture(['name' => 'db', 'ipconfig0' => 'ip=dhcp', 'smbios1' => "uuid={$uuid}"])['data'];

    Http::fake($overrides + [
        '*/qemu/*/config' => Http::response(['data' => $config]),
        '*/qemu/*/pending' => Http::response(['data' => collect($config)
            ->map(fn (mixed $value, string $key) => ['key' => $key, 'value' => $value])->values()->all()]),
        '*/tasks/*/status' => Http::response(taskStatusFixture()),
        '*/qemu/*/migrate' => Http::response(['data' => []]),
        '*/firewall/rules' => Http::response(['data' => []]),
        '*/firewall/aliases' => Http::response(['data' => []]),
        '*/firewall/options' => Http::response(['data' => []]),
        '*/firewall/ipset' => Http::response(['data' => []]),
        '*/cluster/firewall/groups' => Http::response(['data' => []]),
        '*' => Http::response(['data' => 'dummy-upid']),
    ]);
}

/** @return list<string> the requests that reached the server's VMID, reads of its config aside */
function requestsToGuest(bool $onlyWrites = true): array
{
    $vmid = test()->server->vmid;

    return Http::recorded(function (Request $request) use ($vmid, $onlyWrites) {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        $isRead = $request->method() === 'GET';

        if ($isRead && ($onlyWrites || preg_match('#/(config|pending)$#', $path) === 1)) {
            return false;
        }

        return str_contains($path, "/qemu/{$vmid}")
            || (! $isRead && (int) ($request->data()['vmid'] ?? 0) === $vmid)
            || (! $isRead && ($request->data()['path'] ?? null) === "/vms/{$vmid}");
    })->map(fn (array $pair) => $pair[0]->method().' '.parse_url($pair[0]->url(), PHP_URL_PATH))->values()->all();
}

/** Something a parameter of a client method takes. */
function argumentFor(ReflectionParameter $parameter): mixed
{
    $type = $parameter->getType();
    $name = ($type instanceof ReflectionUnionType ? collect($type->getTypes())->first(fn (ReflectionNamedType $type) => $type->isBuiltin()) : $type)?->getName();

    return match (true) {
        $name === 'int' => $parameter->getName() === 'vmid' ? test()->server->vmid : 1,
        $name === 'string' => match ($parameter->getName()) {
            'ip' => '192.0.2.4',
            'link', 'url' => 'https://example.com/debian.iso',
            default => 'x',
        },
        $name === 'bool' => true,
        $name === 'array' => $parameter->getName() === 'volids' ? ['system' => 'local:import/x.qcow2'] : ['x' => 'y'],
        in_array($name, ['callable', Closure::class], true) => fn () => ['name' => 'x'],
        $name === Node::class => test()->node,
        $name === Storage::class => test()->server->storage,
        $name === ImageVersion::class => installableImage()->latestVersion(),
        $name === RangeInterface::class => Single::fromAddress(IPv4::parseString('192.0.2.4')),
        $name !== null && enum_exists($name) => $name::cases()[0],
        $name !== null && class_exists($name) => new $name(...array_map(
            argumentFor(...),
            array_filter((new ReflectionClass($name))->getConstructor()?->getParameters() ?? [], fn (ReflectionParameter $p) => ! $p->isOptional()),
        )),
        default => null,
    };
}

/**
 * Calls a client method for the server and says how it ended. Only the guard's refusal is of
 * interest: what a method makes of the fake answers isn't.
 */
function callClient(ReflectionMethod $method, array $arguments = []): ?Throwable
{
    $client = app($method->class)->setServer(test()->server);

    try {
        $method->invokeArgs($client, $arguments);
    } catch (Throwable $e) {
        return $e;
    }

    return null;
}

/** Runs a job with its middleware, as a worker does. The suite fakes the queue. */
function runJob(object $job): void
{
    app(Pipeline::class)
        ->send($job)
        ->through(method_exists($job, 'middleware') ? $job->middleware() : [])
        ->then(fn (object $job) => app()->call([$job, 'handle']));
}

it('checks every request that changes a VM, whichever client method sends it', function () {
    // Made for a VM that isn't there yet, or for a migration's copy, which the caller has to say.
    $unchecked = ['ProxmoxServerClient::create'];
    $changing = [];
    $silent = [];

    foreach (Finder::create()->files()->in(app_path('Services/Proxmox'))->name('*Client.php') as $file) {
        $class = new ReflectionClass('App\\Services\\Proxmox\\'.str_replace(['/', '.php'], ['\\', ''], $file->getRelativePathname()));

        if ($class->isAbstract() || ! $class->isSubclassOf(ProxmoxClient::class)) {
            continue;
        }

        foreach ($class->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if ($method->class !== $class->name || $method->isStatic() || $method->isConstructor()) {
                continue;
            }

            $name = "{$class->getShortName()}::{$method->name}";
            $arguments = array_map(argumentFor(...), $method->getParameters());

            guestWith(FIXTURE_GUEST_UUID);
            $error = callClient($method, $arguments);
            $isChanging = requestsToGuest() !== [];

            if (Http::recorded()->isEmpty()) {
                $silent[$name] = $error?->getMessage();
            }

            if (! $isChanging) {
                continue;
            }

            $changing[] = $name;

            guestWith(SOMEBODY_ELSES);
            $error = callClient($method, $arguments);

            if (in_array($name, $unchecked, true)) {
                continue;
            }

            expect($error)->toBeInstanceOf(GuestIdentityException::class, "{$name} isn't refused");
            expect(requestsToGuest())->toBe([], "{$name} reached another VM");
        }
    }

    // One that sent nothing wasn't tested: it needs arguments that argumentFor() can make.
    expect($silent)->toBe([])
        ->and(count($changing))->toBeGreaterThan(30)
        ->and($changing)->toContain(
            'ProxmoxBackupClient::backup',
            'ProxmoxBackupClient::restore',
            'ProxmoxConfigClient::update',
            'ProxmoxFirewallClient::createRule',
            'ProxmoxGuestAgentClient::exec',
            'ProxmoxMigrationClient::updateGuestConfig',
            'ProxmoxServerClient::delete',
            'ProxmoxSnapshotClient::restore',
        );
});

it('knows every place that sends something to a VM that may not be the server\'s', function () {
    $uses = [];

    foreach (Finder::create()->files()->in(app_path())->name('*.php') as $file) {
        preg_match_all('/UncheckedGuest::([A-Z_]+)/', $file->getContents(), $matches);

        if ($matches[1] !== []) {
            $uses[$file->getRelativePathname()] = $matches[1];
        }
    }

    ksort($uses);

    // A new one here needs a reason why the VM can't be compared with the server first.
    expect($uses)->toBe([
        // A copy whose UUID was compared by the job.
        'Jobs/Server/RemoveMigrationCopyJob.php' => ['MIGRATION_COPY'],
        // The traffic of all servers, every five minutes.
        'Services/Nodes/ServerUsagesSyncService.php' => ['COMPARED_REGULARLY'],
        // Restores a server whose VM is gone.
        'Services/Proxmox/Server/ProxmoxBackupClient.php' => ['NEW'],
        'Services/Proxmox/Server/ProxmoxServerClient.php' => ['NEW'],
        // An administrator confirmed or imported the VM, and the comparison itself.
        'Services/Servers/GuestIdentityService.php' => ['GETS_ITS_UUID', 'GETS_ITS_UUID', 'COMPARED_BY_CALLER'],
        // What a migration left on another node, compared right before.
        'Services/Servers/MigrationLeftoverService.php' => ['MIGRATION_COPY'],
        // A copy that VerifyMigratedGuestJob compared.
        'Services/Servers/MigrationOnbootService.php' => ['MIGRATION_COPY'],
        // Whether a create whose answer was lost made the VM.
        'Services/Servers/ServerBuildService.php' => ['COMPARED_BY_CALLER'],
    ]);
});

it('knows what Anchor is asked to do, and which of it reaches a VM', function () {
    $methods = [];

    foreach (Finder::create()->files()->in(app_path('Services/Anchor'))->name('*Client.php')->sortByName() as $file) {
        $class = new ReflectionClass('App\\Services\\Anchor\\'.$file->getBasename('.php'));

        foreach ($class->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if (! $method->isConstructor()) {
                $methods[$class->getShortName()][] = $method->name;
            }
        }
    }

    expect($methods)->toBe([
        // Closes the panel's own consoles, which has to work above all when the VM was replaced.
        'AnchorConsoleClient' => ['close'],
        'AnchorMigrationClient' => [
            // Stops the VM and copies it: checked, see below.
            'export',
            // Makes a VM. Anchor refuses a VMID that is taken.
            'install',
            // Everything else is about a job or a file of Anchor's.
            'exportStatus', 'installStatus', 'cancelExport', 'cancelInstall', 'freeSpace', 'discard', 'artifactUrl', 'downloadCa',
        ],
        // Goes by addresses, for the whole node.
        'AnchorPortForwardClient' => ['apply'],
        // Files named by the panel. The VM's config that uses one is written through Proxmox.
        'AnchorSnippetClient' => ['write', 'delete'],
    ]);

    guestWith(SOMEBODY_ELSES);

    expect(fn () => app(AnchorMigrationClient::class)->export($this->server))->toThrow(GuestIdentityException::class);
    Http::assertNotSent(fn (Request $request) => $request->method() !== 'GET');
});

it('refuses a change that is not for the VM of a server, unless it says why', function () {
    guestWith(FIXTURE_GUEST_UUID);
    $client = app(ProxmoxMigrationClient::class);

    expect(fn () => $client->destroyGuest($this->node, 4242))->toThrow(LogicException::class)
        ->and(fn () => $client->setServer($this->server)->updateGuestConfig($this->node, 4242, ['onboot' => 1]))->toThrow(LogicException::class);
    Http::assertNothingSent();

    $client->unchecked(UncheckedGuest::MIGRATION_COPY)->destroyGuest($this->node, 4242);
    Http::assertSentCount(1);

    // Only the copy it returned goes unchecked.
    expect(fn () => $client->destroyGuest($this->node, 4242))->toThrow(LogicException::class);
});

it('asks once for everything one action does', function () {
    guestWith(FIXTURE_GUEST_UUID);
    $firewall = app(ProxmoxFirewallClient::class)->setServer($this->server);

    $firewall->createRule(['type' => 'in', 'action' => 'ACCEPT']);
    $firewall->deleteRule(0);
    app(ProxmoxPowerClient::class)->setServer($this->server)->shutDownOrKill(1);

    Http::assertSentCount(4);

    // The next request or job asks again, and one that goes on for long too.
    app()->forgetScopedInstances();
    app(ProxmoxFirewallClient::class)->setServer($this->server)->deleteRule(0);
    Http::assertSentCount(6);

    $this->travel(1)->minutes();
    app(ProxmoxFirewallClient::class)->setServer($this->server)->deleteRule(0);
    Http::assertSentCount(8);
});

it('needs no request of its own when the config was just read', function () {
    guestWith(FIXTURE_GUEST_UUID);

    app(ProxmoxConfigClient::class)->setServer($this->server)->modify(fn () => ['name' => 'web']);

    expect(Http::recorded()->map(fn (array $pair) => $pair[0]->method())->all())->toBe(['GET', 'PUT']);
});

it('compares a VM once a minute for pages that are read again and again', function () {
    guestWith(FIXTURE_GUEST_UUID, ['*/rrddata*' => Http::response(['data' => []])]);
    $read = function () {
        app()->forgetScopedInstances();
        app(ProxmoxFirewallClient::class)->setServer($this->server)->getRawRules();
    };

    $read();
    $read();
    Http::assertSentCount(3);

    $this->travel(2)->minutes();
    $read();
    Http::assertSentCount(5);

    // Never for a change.
    app()->forgetScopedInstances();
    app(ProxmoxFirewallClient::class)->setServer($this->server)->deleteRule(0);
    Http::assertSentCount(7);
});

it('fails the way the request itself would when the node doesn\'t answer', function () {
    Http::swap(new Factory);
    Http::fake(fn () => throw new ConnectionException('cURL error 28: Connection timed out'));

    expect(fn () => app(ProxmoxPowerClient::class)->setServer($this->server)->shutDownOrKill(1))->toThrow(ConnectionException::class);

    Http::swap(new Factory);
    Http::fake(['*' => Http::response(['data' => null], 595)]);

    expect(fn () => app(ProxmoxFirewallClient::class)->setServer($this->server)->deleteRule(0))->toThrow(RequestException::class);

    $this->actingAs($this->user)
        ->putJson("/api/client/v1/servers/{$this->server->uuid}/settings/hardware/boot-order", ['order' => ['scsi0']])
        ->assertJsonPath('code', 'node_unreachable');

    expect($this->server->fresh()->flagged_at)->toBeNull();
});

it('leaves it to Proxmox to say that there is no VM', function () {
    Http::swap(new Factory);
    Http::fake(['*' => Http::response(['data' => null, 'message' => "Configuration file 'nodes/pve/qemu-server/100.conf' does not exist\n"], 500)]);

    expect(fn () => app(ProxmoxFirewallClient::class)->setServer($this->server)->deleteRule(0))->toThrow(RequestException::class);
    expect(requestsToGuest())->toHaveCount(1);
});

it('refuses a customer\'s and an administrator\'s change to another VM', function (Closure $act) {
    guestWith(SOMEBODY_ELSES);

    $act->call($this)->assertConflict()->assertJsonPath('code', 'guest_not_recognized');

    expect(requestsToGuest())->toBe([])
        ->and($this->server->fresh()->flag_reason)->toBe(ServerFlagReason::IDENTITY_MISMATCH)
        ->and(Backup::query()->count())->toBe(0);
})->with(function () {
    $rule = ['direction' => 'in', 'action' => 'ACCEPT', 'protocol' => 'tcp', 'destination_port' => '22', 'enabled' => true];
    $options = ['inbound_policy' => 'DROP', 'outbound_policy' => 'ACCEPT', 'inbound_log_level' => 'nolog', 'outbound_log_level' => 'nolog'];

    foreach (['client/v1' => 'user', 'admin' => 'admin'] as $area => $who) {
        $url = fn (object $test) => "/api/{$area}/servers/{$test->server->uuid}";

        yield "{$area}: backup" => [fn () => $this->actingAs($this->{$who})->postJson($url($this).'/backups', [
            'name' => 'nightly', 'mode' => 'snapshot', 'compression_type' => 'zstd', 'is_locked' => false,
        ])];
        yield "{$area}: nameservers" => [fn () => $this->actingAs($this->{$who})->putJson($url($this).'/settings/network', ['nameservers' => ['1.1.1.1']])];
        yield "{$area}: SSH keys" => [fn () => $this->actingAs($this->{$who})->withSession(confirmedSession())
            ->putJson($url($this).'/settings/auth', ['type' => 'ssh_keys', 'ssh_keys' => ''])];
        yield "{$area}: serial console" => [fn () => $this->actingAs($this->{$who})->postJson($url($this).'/settings/hardware/serial-console')];
        yield "{$area}: firewall policy" => [fn () => $this->actingAs($this->{$who})->putJson($url($this).'/firewall/options', $options)];
        yield "{$area}: firewall rule" => [fn () => $this->actingAs($this->{$who})->postJson($url($this).'/firewall/rules', $rule)];
        yield "{$area}: firewall log" => [fn () => $this->actingAs($this->{$who})->getJson($url($this).'/firewall/log')];
    }

    yield 'client: hostname' => [fn () => $this->actingAs($this->user)
        ->postJson("/api/client/v1/servers/{$this->server->uuid}/settings/rename", ['name' => 'web', 'hostname' => 'web.example.com'])];
    yield 'client: graphs' => [fn () => $this->actingAs($this->user)
        ->getJson("/api/client/v1/servers/{$this->server->uuid}/statistics?from=hour")];
    yield 'client: SSH keys, read' => [fn () => $this->actingAs($this->user)
        ->getJson("/api/client/v1/servers/{$this->server->uuid}/settings/auth")];
    yield 'admin: hostname' => [fn () => $this->actingAs($this->admin)
        ->patchJson("/api/admin/servers/{$this->server->uuid}", ['name' => 'web', 'hostname' => 'web.example.com'])];
    yield 'admin: speed limit and vCPUs' => [fn () => $this->actingAs($this->admin)
        ->patchJson("/api/admin/servers/{$this->server->uuid}/settings/build", ['limits' => ['cpu' => 3, 'speed_limit' => 1024 ** 2]])];
    yield 'admin: another disk' => [function () {
        guestWith(SOMEBODY_ELSES, ['*/nodes/*/storage' => Http::response(['data' => []])]);

        return $this->actingAs($this->admin)
            ->postJson("/api/admin/servers/{$this->server->uuid}/disks", ['storage_id' => $this->server->storage_id, 'size' => 10 * 1024 ** 3]);
    }];
    yield 'admin: CPU type' => [fn () => $this->actingAs($this->admin)
        ->patchJson("/api/admin/servers/{$this->server->uuid}/settings/hardware", ['cpu_type' => 'host'])];
});

it('keeps the flag when the request that found it out is rolled back', function () {
    guestWith(SOMEBODY_ELSES);

    expect(fn () => DB::transaction(fn () => app(ProxmoxFirewallClient::class)->setServer($this->server)->deleteRule(0)))
        ->toThrow(GuestIdentityException::class);

    expect($this->server->fresh()->flag_reason)->toBe(ServerFlagReason::IDENTITY_MISMATCH);
});

it('does not save what the caller was still changing on the server', function () {
    $this->server->forceFill(['smbios_uuid' => null])->save();
    Address::factory()->create(['address_block_id' => AddressBlock::factory()->create()->id, 'ip' => '192.0.2.10', 'server_id' => $this->server->id]);
    guestWith(SOMEBODY_ELSES, ['*/qemu/*/config' => Http::response(serverConfigFixture(['ipconfig0' => 'ip=192.0.2.10/24', 'smbios1' => 'uuid='.SOMEBODY_ELSES]))]);

    $this->server->name = 'not saved yet';
    app(ProxmoxFirewallClient::class)->setServer($this->server)->deleteRule(0);

    expect($this->server->fresh())->smbios_uuid->toBe(SOMEBODY_ELSES)->name->not->toBe('not saved yet')
        ->and($this->server->isDirty('name'))->toBeTrue();
});

it('ends a background job quietly, with the server flagged once', function (Closure $job) {
    guestWith(SOMEBODY_ELSES);
    $this->server->forceFill(['tags' => ['web'], 'proxmox_tags_pending' => true])->save();
    FirewallPolicy::factory()->create();

    foreach (range(1, 2) as $run) {
        app()->forgetScopedInstances();
        runJob($job->call($this));
    }

    expect(requestsToGuest())->toBe([])
        ->and($this->server->fresh()->flag_reason)->toBe(ServerFlagReason::IDENTITY_MISMATCH)
        ->and(DB::table('firewall_policy_syncs')->count())->toBe(0);
})->with([
    'speed limit' => [fn () => new SyncServerRateLimitJob($this->server)],
    'network' => [fn () => new SyncNetworkSettingsJob($this->server)],
    'tags' => [fn () => new SyncServerProxmoxTagsJob($this->server->id)],
    'firewall policies' => [fn () => new SyncServerFirewallPoliciesJob($this->server->id)],
    'firewall policies of the node' => [fn () => new ReconcileFirewallPoliciesJob($this->node->id)],
    'Windows setup' => [fn () => new PrepareWindowsGuestJob($this->server, 'Correct-Horse-9!')],
]);

it('counts no traffic of another VM once the server is flagged, and never asks twice', function () {
    guestWith(FIXTURE_GUEST_UUID, ['*rrddata*' => Http::response(['data' => []])]);
    app(ServerUsagesSyncService::class)->handle($this->node->fresh());
    Http::assertSentCount(1);

    // Every ten minutes, for every server.
    guestWith(SOMEBODY_ELSES);
    runJob(new SyncServerRateLimitJob($this->server));

    guestWith(SOMEBODY_ELSES);
    app(ServerUsagesSyncService::class)->handle($this->node->fresh());
    Http::assertNothingSent();
});
