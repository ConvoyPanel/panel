<?php

use App\Enums\Server\DeploymentStatus;
use App\Enums\Server\DeploymentType;
use App\Enums\Server\ServerLifecycle;
use App\Models\Address;
use App\Models\AddressBlock;
use App\Models\AddressBlockGroup;
use App\Models\Backup;
use App\Models\BackupPolicy;
use App\Models\BackupSchedule;
use App\Models\FirewallPolicy;
use App\Models\ISO;
use App\Models\NetworkInterface;
use App\Models\Node;
use App\Models\PortForward;
use App\Models\ServerDisk;
use App\Models\Storage;
use App\Services\Api\CreateApplicationTokenService;
use Illuminate\Http\Client\Request;
use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;

/*
| Every endpoint of a server, called while something else is done to the server. A new endpoint is
| in here by itself: it either answers without touching the VM or refuses with a code.
*/

/**
 * What each endpoint is sent that gets past its validation. The others are refused before that.
 *
 * @return array<string, array<string, mixed>>
 */
function unfinishedPayloads(object $test): array
{
    $reinstall = ['image_uuid' => installableImage()->uuid, 'account_password' => 'Correct-Horse-9!', 'should_start_on_completion' => true];

    return [
        'PATCH ' => ['name' => 'renamed', 'hostname' => 'renamed.example.com'],
        'POST /power' => ['command' => 'start'],
        'PATCH /settings/build' => ['limits' => ['cpu' => 3, 'bandwidth' => 1024 ** 4]],
        'POST /settings/reinstall' => $reinstall,
        'POST /disks' => ['storage_id' => $test->storage->id, 'size' => 10 * 1024 ** 3],
        'PATCH /disks/{disk}' => ['size' => 30 * 1024 ** 3],
        'POST /disks/{disk}/move' => ['storage_id' => $test->otherStorage->id],
        'POST /addresses' => ['address_ids' => [$test->free->id]],
        'POST /migration' => ['node_id' => $test->target->id],
        'POST /backups/{backup}/restore' => ['shut_down' => true],
    ];
}

beforeEach(function () {
    Queue::fake();
    [$this->owner, $this->node, $this->server] = createServerModel();
    $this->server->update(['smbios_uuid' => FIXTURE_GUEST_UUID]);
    $this->admin = admin();
    $this->storage = Storage::query()->firstOrFail();

    $interface = NetworkInterface::create([
        'node_id' => $this->node->id, 'name' => 'natnet', 'sdn_zone' => 'natnet',
        'port_forward_start' => 20000, 'port_forward_end' => 20009, 'port_forward_limit' => 3,
    ]);
    $pool = AddressBlockGroup::factory()->create();
    $pool->networkInterfaces()->attach($interface);
    $block = AddressBlock::factory()->create(['address_block_group_id' => $pool->id]);
    $address = Address::factory()->create(['server_id' => $this->server->id, 'address_block_id' => $block->id]);
    $this->free = Address::factory()->create(['address_block_id' => $block->id]);
    $this->server->update(['network_interface_id' => $interface->id]);
    $this->target = Node::factory()->create();
    $this->otherStorage = Storage::factory()->create(['pve_content' => 'images']);
    $this->node->storages()->syncWithoutDetaching($this->otherStorage);

    $this->parameters = [
        'server' => $this->server->uuid,
        'backup' => Backup::factory()->for($this->server)->create()->uuid,
        'backupSchedule' => BackupSchedule::factory()->create(['server_id' => $this->server->id])->uuid,
        'backupPolicy' => BackupPolicy::factory()->create()->uuid,
        'firewallPolicy' => FirewallPolicy::factory()->create()->uuid,
        'port_forward' => PortForward::create([
            'server_id' => $this->server->id, 'network_interface_id' => $interface->id, 'address_id' => $address->id,
            'protocol' => 'tcp', 'public_port' => 20000, 'private_port' => 22,
        ])->getRouteKey(),
        'subuser' => $this->server->subusers()->create(['user_id' => admin()->id, 'permissions' => []])->getRouteKey(),
        'disk' => ServerDisk::factory()->secondary()->create(['server_id' => $this->server->id, 'storage_id' => $this->storage->id, 'interface' => 'scsi1'])->getRouteKey(),
        'address' => $address->id,
        'iso' => ISO::factory()->create()->uuid,
        'drive' => 'ide2',
        'position' => 0,
        'destination' => 1,
    ];
    $this->payloads = unfinishedPayloads($this);

    // What the node says of the VM, or null when it has none.
    $this->config = null;
    $gone = ['data' => null, 'message' => "Configuration file 'nodes/pve/qemu-server/100.conf' does not exist"];

    Http::fake([
        '*/qemu/*' => fn (Request $request) => match (true) {
            $this->config === null => Http::response($gone, 500),
            str_ends_with($request->url(), '/config') => Http::response(['data' => $this->config]),
            str_ends_with($request->url(), '/status/current') => Http::response(['data' => serverStateFixture(['status' => 'stopped', 'uptime' => 0])]),
            $request->method() === 'GET' => Http::response(['data' => []]),
            default => Http::response(['data' => 'dummy-upid']),
        },
        '*/tasks/*/status' => Http::response(taskStatusFixture()),
        '*' => Http::response(['data' => []]),
    ]);

    /** Calls every endpoint below the prefix. Returns what each answered, and the calls that changed a VM. */
    $this->callAll = function (string $prefix, Closure $as): array {
        $answers = [];
        $changes = [];

        $routes = collect(Route::getRoutes()->getRoutes())
            ->filter(fn (LaravelRoute $route): bool => preg_match("#^{$prefix}/servers/\{server}(/|$)#", $route->uri()) === 1);

        foreach ($routes as $route) {
            $method = $route->methods()[0];
            $path = str($route->uri())->after('{server}')->toString();
            $url = '/'.preg_replace_callback('/\{(\w+)}/', fn (array $match): string => (string) $this->parameters[$match[1]], $route->uri());
            $before = Http::recorded(fn (Request $request): bool => $request->method() !== 'GET')->count();

            // Each one finds the server the way the one before did.
            DB::beginTransaction();
            auth()->forgetGuards();
            $response = $as()->json($method, $url, $this->payloads["{$method} {$path}"] ?? []);
            DB::rollBack();
            Cache::flush();

            $answers["{$method} {$path}"] = $response->status().($response->status() >= 400 ? ' '.$response->json('code') : '');

            if (Http::recorded(fn (Request $request): bool => $request->method() !== 'GET')->count() > $before) {
                $changes[] = "{$method} {$path}";
            }
        }

        // Guards against the filter silently matching nothing.
        expect($answers)->not->toBeEmpty();

        return [$answers, $changes];
    };
});

/** What an administrator can prepare for a server that has no VM yet. Its next install applies it. */
const PREPARATIONS = [
    'PATCH ', 'DELETE ',
    'POST /disks', 'PATCH /disks/{disk}', 'POST /disks/{disk}/move', 'DELETE /disks/{disk}',
    'POST /addresses', 'POST /addresses/{address}/primary', 'DELETE /addresses/{address}',
    'PATCH /settings/build', 'POST /settings/suspend', 'POST /settings/unsuspend',
];

/** The stage, its deployment, what Proxmox says of the VM, and what administrators and customers can change. */
const UNFINISHED = [
    'waiting for an image' => [
        ServerLifecycle::DEFERRED_OS_SELECTION, null, null,
        [...PREPARATIONS, 'POST /settings/reinstall'], ['POST /settings/reinstall'],
    ],
    'installing, before its VM is created' => [
        ServerLifecycle::INSTALLING, DeploymentType::INSTALL, null,
        ['DELETE ', 'POST /settings/suspend', 'POST /settings/unsuspend'], [],
    ],
    'installing, while its VM is created' => [
        ServerLifecycle::INSTALLING, DeploymentType::INSTALL, ['lock' => 'create'],
        ['DELETE ', 'POST /settings/suspend', 'POST /settings/unsuspend'], [],
    ],
    'rebuilding' => [
        ServerLifecycle::INSTALLING, DeploymentType::REINSTALL, ['lock' => 'create'],
        ['DELETE ', 'POST /settings/suspend', 'POST /settings/unsuspend'], [],
    ],
    'install failed' => [
        ServerLifecycle::INSTALL_FAILED, DeploymentType::INSTALL, ['lock' => 'create'],
        [...PREPARATIONS, 'POST /retry-installation'], ['POST /retry-installation'],
    ],
    'restoring a backup' => [
        ServerLifecycle::RESTORING_BACKUP, DeploymentType::RESTORE, ['lock' => 'create'],
        ['POST /settings/suspend', 'POST /settings/unsuspend'], [],
    ],
    'migrating' => [
        ServerLifecycle::MIGRATING, DeploymentType::MIGRATE, ['lock' => 'migrate', 'smbios1' => 'uuid='.FIXTURE_GUEST_UUID],
        ['DELETE /migration', 'POST /settings/suspend', 'POST /settings/unsuspend'], [],
    ],
    'deleting' => [ServerLifecycle::DELETING, DeploymentType::DELETE, null, [], []],
    'deletion failed' => [ServerLifecycle::DELETION_FAILED, DeploymentType::DELETE, ['lock' => 'create'], ['PATCH ', 'DELETE '], []],
];

it('answers every endpoint of an unfinished server without touching its VM', function (
    string $api,
    ServerLifecycle $lifecycle,
    ?DeploymentType $type,
    ?array $config,
    array $forAdmins,
    array $forCustomers,
) {
    $this->server->update(['lifecycle' => $lifecycle]);
    $this->config = $config;

    if ($type !== null) {
        $status = $lifecycle->isBusy() ? DeploymentStatus::RUNNING : DeploymentStatus::FAILED;
        $this->server->deployments()->create([
            'type' => $type, 'status' => $status, 'should_start_on_completion' => true, 'requested_at' => now(), 'started_at' => now(),
        ])->addSteps([['name' => 'import', 'status' => $status]]);
    }

    $token = app(CreateApplicationTokenService::class)->handle($this->admin, 'billing', ['*'])->plainTextToken;
    [$answers, $changes] = ($this->callAll)($api, fn () => match ($api) {
        'api/client/v1' => $this->withoutToken()->actingAs($this->owner)->withSession(confirmedSession()),
        'api/admin' => $this->withoutToken()->actingAs($this->admin)->withSession(confirmedSession()),
        'api/application/v1' => $this->withToken($token),
    });

    $accepted = collect($answers)->filter(fn (string $answer, string $endpoint): bool => (int) $answer < 400 && ! str_starts_with($endpoint, 'GET '))->keys();
    $expected = $api === 'api/client/v1' ? $forCustomers : $forAdmins;

    // Suspending stops whatever runs. An install leaves the VM of a suspended server off itself.
    $isStopped = $api !== 'api/client/v1'
        && in_array($lifecycle, [ServerLifecycle::INSTALL_FAILED, ServerLifecycle::RESTORING_BACKUP, ServerLifecycle::MIGRATING], true);

    expect(array_filter($answers, fn (string $answer): bool => (int) $answer >= 500))->toBe([])
        ->and($accepted->sort()->values()->all())->toBe(collect($expected)->sort()->values()->all())
        ->and($changes)->toBe($isStopped ? ['POST /settings/suspend'] : []);
})->with(['api/client/v1', 'api/admin', 'api/application/v1'])->with(UNFINISHED);

it('changes what only the panel has of a server that is busy, and nothing that its VM has', function (ServerLifecycle $lifecycle, bool $takesQuota) {
    $this->config = ['smbios1' => 'uuid='.FIXTURE_GUEST_UUID];
    $this->server->update(['lifecycle' => $lifecycle]);
    $this->actingAs($this->admin);
    $url = "/api/admin/servers/{$this->server->uuid}";
    $before = $this->server->fresh()->only('hostname', 'cpu');

    $this->patchJson($url, ['name' => 'renamed'])->assertOk();
    $this->patchJson($url, ['name' => 'again', 'hostname' => 'other.example.com'])->assertConflict()->assertJsonPath('code', 'server_busy');
    $this->patchJson("{$url}/settings/build", ['limits' => ['cpu' => 3]])->assertConflict()->assertJsonPath('code', 'server_busy');
    $quota = $this->patchJson("{$url}/settings/build", ['limits' => ['bandwidth' => 5 * 1024 ** 4]]);
    $takesQuota ? $quota->assertOk() : $quota->assertConflict()->assertJsonPath('code', 'server_busy');

    expect($this->server->fresh()->only('hostname', 'cpu'))->toBe($before)
        ->and($this->server->fresh()->name)->toBe('renamed')
        ->and(Http::recorded(fn (Request $request): bool => $request->method() !== 'GET')->count())->toBe(0);
})->with([
    'installing' => [ServerLifecycle::INSTALLING, false],
    'restoring a backup' => [ServerLifecycle::RESTORING_BACKUP, true],
    'migrating' => [ServerLifecycle::MIGRATING, true],
]);

it('asks to wait for a VM that is still being created before it is replaced', function () {
    $this->server->update(['lifecycle' => ServerLifecycle::INSTALL_FAILED]);
    $this->config = ['lock' => 'create'];

    $this->actingAs($this->owner)->postJson("/api/client/v1/servers/{$this->server->uuid}/settings/reinstall", $this->payloads['POST /settings/reinstall'])
        ->assertConflict()
        ->assertJsonPath('code', 'server_locked')
        ->assertJsonPath('message', "The server's virtual machine is still being created on its node. Try again when that has finished.");

    expect($this->server->fresh()->flagged_at)->toBeNull();
});
