<?php

use App\Enums\Admin\AdminPermission;
use App\Enums\Server\ServerPermission;
use App\Http\Middleware\SignAnchorResponse;
use App\Models\AdminRole;
use App\Models\Backup;
use App\Models\ImageDefinition;
use App\Models\ImageGroup;
use App\Models\Node;
use App\Models\Passkey;
use App\Models\Server;
use App\Models\ServerSubuser;
use App\Models\Storage;
use App\Models\User;
use App\Services\Anchor\PanelIdentity;
use App\Services\Servers\ServerCreationService;
use App\Settings\OAuthSettings;
use App\Support\Anchor\AnchorProtocol;
use App\Support\Anchor\PanelKey;
use App\Support\Outbound\HostResolver;
use App\Support\Outbound\RedirectFollower;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Queue\QueueServiceProvider;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Spatie\LaravelPasskeys\Support\CredentialRecordConverter;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Uid\Uuid;
use Tests\TestCase;
use Webauthn\CredentialRecord;
use Webauthn\TrustPath\EmptyTrustPath;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "uses()" function to bind a different classes or traits.
|
*/

uses(
    TestCase::class,
    RefreshDatabase::class,
)->beforeEach(function () {
    Http::preventStrayRequests();
    Queue::fake();
})->in('Feature', 'Unit');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

// expect()->extend('toBeOne', function () {
//    return $this->toBe(1);
// });

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

/**
 * A root admin.
 *
 * Lives here rather than in a test file because two suites had each declared
 * their own identical copy -- and Pest's test-file functions are global, so the
 * second one to load made the whole run die with "Cannot redeclare admin()"
 * before a single test executed.
 */
function admin(): User
{
    return User::factory()->create(['is_root_admin' => true]);
}

/**
 * Assert a request got past the gate.
 *
 * Authorization suites care that the caller was let through, not that the hypervisor fixture
 * behind the endpoint happened to satisfy the controller. Asserting a 2xx ties the two together
 * and makes a permission test fail for reasons that have nothing to do with permissions.
 */
function assertReached(TestResponse $response): void
{
    expect($response->status())
        ->not->toBe(Response::HTTP_FORBIDDEN)
        ->not->toBe(Response::HTTP_NOT_FOUND);
}

/**
 * An operator holding exactly the given admin permissions, under a role of its own.
 *
 * Deliberately not a system role: a test that asserted against Support's list would start failing
 * the day somebody widened Support, which is a product decision rather than a regression.
 *
 * @param  list<AdminPermission>  $permissions
 */
function operator(array $permissions): User
{
    $role = AdminRole::create([
        'name' => 'Role '.Str::random(8),
        'description' => null,
        'permissions' => array_map(fn (AdminPermission $p): string => $p->value, $permissions),
    ]);

    return User::factory()->create(['admin_role_id' => $role->id]);
}

/**
 * Share a server with a new account holding exactly the given permissions.
 *
 * @param  list<ServerPermission>  $permissions
 */
function subuser(Server $server, array $permissions, ?User $user = null): User
{
    $user ??= User::factory()->create();

    ServerSubuser::create([
        'server_id' => $server->id,
        'user_id' => $user->id,
        'permissions' => array_map(fn (ServerPermission $p): string => $p->value, $permissions),
    ]);

    return $user;
}

/**
 * Session state that satisfies RequireIdentityConfirmation (a 300s window).
 *
 * Pair with `actingAs()` on any account route that mints or revokes a
 * credential — passkeys, 2FA, API tokens, SSH keys. A logged-in session alone
 * is deliberately not enough for those.
 */
function confirmedSession(): array
{
    return ['auth.identity_confirmed_at' => now()->timestamp];
}

/** Persist a valid passkey record for auth and account feature tests. */
function secondFactorPasskey(User $user): Passkey
{
    $source = CredentialRecordConverter::toPublicKeyCredentialSource(
        CredentialRecord::create(
            publicKeyCredentialId: random_bytes(16),
            type: 'public-key',
            transports: ['internal'],
            attestationType: 'none',
            trustPath: new EmptyTrustPath,
            aaguid: Uuid::fromString('00000000-0000-0000-0000-000000000000'),
            credentialPublicKey: 'pubkey-bytes',
            userHandle: $user->uuid,
            counter: 0,
        ),
    );

    $passkey = new Passkey(['name' => 'Test passkey']);
    $passkey->data = $source;
    $user->passkeys()->save($passkey);

    return $passkey;
}

/** A change of plan that sends a server's own limits back, with changes by their dotted names. */
function buildBody(Server $server, array $changes = []): array
{
    $body = ['limits' => [
        'cpu' => $server->cpu,
        'memory' => $server->memory,
        'disk' => $server->disk,
        'bandwidth' => $server->bandwidth_limit,
        'backups' => ['count' => $server->backup_count_limit, 'size' => $server->backup_size_limit],
    ]];

    foreach ($changes as $key => $value) {
        Arr::set($body, $key, $value);
    }

    return $body;
}

function createServerModel(): array
{
    /** @var User $user */
    $user = User::factory()->create();
    /** @var Node $node */
    $node = Node::factory()->create();
    $service = app(ServerCreationService::class);
    /** @var Server $server */
    $server = Server::factory()->create(function () use ($user, $node, $service) {
        $uuid = $service->generateUniqueUuidCombo();

        return [
            'uuid' => $uuid,
            'uuid_short' => substr($uuid, 0, 8),
            'user_id' => $user,
            'node_id' => $node,
            // Its guest is the one fakeProxmox() answers with.
            'smbios_uuid' => FIXTURE_GUEST_UUID,
        ];
    });

    // Make the server's storage available on its node (backup/iso operations
    // resolve a capability-matched storage from the node).
    $node->storages()->attach($server->storage);

    return [
        $user,
        $node,
        $server,
    ];
}

/** The SMBIOS UUID of the guest in the config fixture. */
const FIXTURE_GUEST_UUID = '11fe2c20-4b5e-48b5-bc59-83a7ce139fbd';

/**
 * The Proxmox VM config fixture as a decoded array, optionally merged with extra
 * top-level keys (e.g. an `ide3` line to simulate a mounted ISO).
 *
 * @param  array<string, mixed>  $extra
 * @return array<string, mixed>
 */
function serverConfigFixture(array $extra = []): array
{
    $config = json_decode(
        file_get_contents(base_path('tests/Fixtures/Repositories/Server/GetServerConfigData.json')),
        true,
    );
    $config['data'] = array_merge($config['data'], $extra);

    return $config;
}

/**
 * Fake the Proxmox HTTP API: every `.../config` read returns the config fixture,
 * everything else returns a dummy task upid. Pass $overrides to add or replace
 * specific URL patterns; they are matched first (Http::fake is first-match-wins)
 * and win over the defaults on a key collision.
 *
 * @param  array<string, mixed>  $overrides
 */
function fakeProxmox(array $overrides = []): void
{
    Http::fake($overrides + [
        '*/config' => Http::response(serverConfigFixture(), 200),
        '*/pending' => Http::response(['data' => []], 200),
        '*/status/current' => Http::response(['data' => serverStateFixture(['status' => 'stopped', 'uptime' => 0])], 200),
        '*/tasks/*/status' => Http::response(taskStatusFixture(), 200),
        '*/cluster/status' => Http::response(['data' => []], 200),
        '*/content?content=backup*' => backupListing(),
        '*/nodes/*/storage' => Http::response(['data' => []], 200),
        '*' => Http::response(['data' => 'dummy-upid'], 200),
    ]);
}

/**
 * A running guest as `/status/current` reports it.
 *
 * @param  array<string, mixed>  $extra
 * @return array<string, mixed>
 */
function serverStateFixture(array $extra = []): array
{
    return $extra + ['status' => 'running', 'uptime' => 3600, 'cpu' => 0.1, 'maxmem' => 2147483648, 'mem' => 1073741824];
}

/**
 * Answers a storage's list of backups with an archive for each one the panel has on record there,
 * the way a node does that lost none of them.
 */
function backupListing(): Closure
{
    return function (Request $request) {
        preg_match('#/storage/([^/]+)/content#', $request->url(), $matches);

        return Http::response(['data' => Backup::query()
            ->whereNotNull('file_name')
            ->whereRelation('storage', 'name', rawurldecode($matches[1]))
            ->get()
            ->map(fn (Backup $backup): array => [
                'volid' => "{$backup->storage->name}:backup/{$backup->file_name}",
                'format' => 'vma.zst',
                'content' => 'backup',
                'size' => (int) $backup->size,
                'ctime' => $backup->created_at->timestamp,
                'vmid' => 100,
            ])
            ->all(),
        ]);
    };
}

/**
 * What a restore reads before it starts: the guest's config and firewall, and the config in the
 * backup, which holds the same disk.
 *
 * @return array<string, mixed>
 */
function fakeRestorePreflight(): array
{
    $disk = fn (): string => Storage::query()->orderBy('id')->value('name').':vm-100-disk-0,size=20G';

    return [
        '*/content?content=backup*' => backupListing(),
        '*/vzdump/extractconfig*' => fn () => Http::response(['data' => "boot: order=scsi0\nscsi0: {$disk()}\nsmbios1: uuid=".FIXTURE_GUEST_UUID."\n"]),
        '*/config' => fn () => Http::response(['data' => ['boot' => 'order=scsi0', 'scsi0' => $disk(), 'digest' => 'abc', 'smbios1' => 'uuid='.FIXTURE_GUEST_UUID]]),
        '*/api2/json/nodes/*/storage' => Http::response(['data' => []]),
        '*/firewall/rules' => Http::response(['data' => []]),
        '*/firewall/aliases' => Http::response(['data' => []]),
        '*/firewall/options' => Http::response(['data' => []]),
    ];
}

/**
 * Fake the node's bridge list, `GET /nodes/{node}/network`, which the panel
 * reads to keep each interface's VLAN settings in step with Proxmox. Each
 * entry is a bridge as PVE describes it; `type` defaults to a Linux bridge.
 *
 * @param  list<array<string, mixed>>  $bridges
 * @param  array<string, mixed>  $overrides  further URL patterns, matched first
 */
function fakeNodeBridges(array $bridges, array $overrides = []): void
{
    Http::fake($overrides + [
        '*/network*' => Http::response([
            'data' => array_map(fn (array $bridge): array => $bridge + ['type' => 'bridge', 'active' => 1], $bridges),
        ]),
    ]);
}

/**
 * A finished, successful Proxmox task, as `/nodes/{node}/tasks/{upid}/status`
 * reports it.
 *
 * The catch-all above answers every non-config call with a UPID, and anything
 * that then waits on that task -- a disk resize, for one -- reads it back here.
 * Without this the wait would be handed the UPID string where it expects a task
 * object and would sit out its whole polling window on every such test. Proxmox's answer has no
 * `endtime`: only the task list does.
 *
 * @param  array<string, mixed>  $extra
 * @return array<string, mixed>
 */
function taskStatusFixture(array $extra = []): array
{
    return ['data' => array_merge([
        'upid' => 'dummy-upid',
        'node' => 'node',
        'pid' => 1234,
        'pstart' => 1234,
        'starttime' => 1700000000,
        'type' => 'resize',
        'id' => '100',
        'user' => 'root@pam',
        'status' => 'stopped',
        'exitstatus' => 'OK',
    ], $extra)];
}

/**
 * `GET /nodes/{node}/qemu/{vmid}/migrate` as PVE answers it, permissive by
 * default: the guest is stopped, both members are allowed, nothing is local.
 * Override a key to say otherwise.
 *
 * @param  array<string, mixed>  $extra
 * @return array<string, mixed>
 */
function migratePreconditions(array $extra = []): array
{
    return ['data' => array_merge([
        'running' => false,
        'allowed_nodes' => ['pve1', 'pve2'],
        'not_allowed_nodes' => [],
        'local_disks' => [],
        'local_resources' => [],
    ], $extra)];
}

/** Run queued chains inline, so a failure reaches the chain's catch. */
function runQueueInline(): void
{
    app()->register(QueueServiceProvider::class, true);
    Queue::clearResolvedInstance('queue');
    config()->set('queue.default', 'sync');
}

/**
 * Fake the migration preflight and answer everything else with a task upid.
 *
 * @param  array<string, mixed>  $data  merged into the preflight response
 */
function fakeMigrationPreflight(array $data = []): void
{
    Http::fake([
        '*/qemu/*/migrate*' => Http::response(migratePreconditions($data), 200),
        ...answeringNode(),
        '*' => Http::response(['data' => 'dummy-upid'], 200),
    ]);
}

/**
 * What an operation asks a node before it touches a server: whose VM it is, and
 * whether the cluster has quorum. For fakes that answer the rest with a task.
 *
 * @return array<string, Closure>
 */
function answeringNode(): array
{
    return [
        '*/cluster/status' => fn () => Http::response(['data' => [
            ['type' => 'cluster', 'name' => 'prod', 'nodes' => 2, 'quorate' => 1],
        ]]),
        '*/pending' => fn () => Http::response(['data' => []]),
        '*/nodes/*/storage' => fn () => Http::response(['data' => []]),
        // Any other method is a write, which the catch-all answers.
        '*/config' => fn (Request $request) => $request->method() === 'GET'
            ? Http::response(['data' => []])
            : null,
    ];
}

/**
 * An image definition with one active version, for creates and rebuilds that install an OS.
 */
function installableImage(): ImageDefinition
{
    $group = ImageGroup::create(['uuid' => (string) Str::uuid(), 'name' => 'Linux']);
    $definition = ImageDefinition::create([
        'image_group_id' => $group->id,
        'name' => 'Debian 13',
        'ostype' => 'l26',
    ]);
    $definition->versions()->create([
        'version' => '1.0.0',
        'is_active' => true,
        'disks' => [[
            'slot' => 'scsi0',
            'role' => 'system',
            'url' => 'https://example.invalid/disk.qcow2',
            'path' => null,
            'sha256' => str_repeat('a', 64),
            'size' => 1024,
            'virtual_size' => 2048,
            'format' => 'qcow2',
        ]],
    ]);

    return $definition;
}

/**
 * Sets sign-in settings the way Settings → Single sign-on would. They are the only source for
 * the bundled providers, so tests set them here rather than through config().
 *
 * @param  array<string, mixed>  $values  OAuthSettings properties
 */
function oauthSettings(array $values): void
{
    $settings = app(OAuthSettings::class);

    foreach ($values as $property => $value) {
        $settings->{$property} = $value;
    }

    $settings->save();
}

/**
 * Gives the panel a key directory of its own, holding these seeds (hex) as its
 * current and next key. With no current seed the panel creates one on first
 * use. Removed after the test.
 */
function panelKeys(?string $currentSeed = null, ?string $nextSeed = null): string
{
    $directory = sys_get_temp_dir().'/convoy-test-keys-'.bin2hex(random_bytes(6));
    mkdir($directory, 0700);
    config(['convoy.panel_identity.directory' => $directory]);
    app()->forgetScopedInstances();

    foreach ([PanelIdentity::KEY_FILE => $currentSeed, PanelIdentity::NEXT_KEY_FILE => $nextSeed] as $file => $seed) {
        if ($seed !== null) {
            file_put_contents("{$directory}/{$file}", (new PanelKey(hex2bin($seed)))->toFile());
        }
    }

    (fn () => $this->beforeApplicationDestroyed(fn () => File::deleteDirectory($directory)))->call(test());

    return $directory;
}

/**
 * Checks a response's Convoy-Signature against the key and the nonce the
 * request sent, and returns the header's key id.
 */
function assertSignedBy(TestResponse $response, PanelKey $key, string $nonce = ''): string
{
    $header = (string) $response->headers->get(AnchorProtocol::SIGNATURE_HEADER);

    expect($header)->toMatch('/^v1 key=[0-9a-f]{16} ts=\d+ sig=[A-Za-z0-9_-]{86}$/');
    preg_match('/^v1 key=(\S+) ts=(\d+) sig=(\S+)$/', $header, $parts);
    [, $keyId, $timestamp, $signature] = $parts;

    $message = SignAnchorResponse::message(
        $response->getStatusCode(),
        $nonce,
        (int) $timestamp,
        (string) $response->getContent(),
    );

    expect($keyId)->toBe($key->keyId())
        ->and(abs(time() - (int) $timestamp))->toBeLessThanOrEqual(5)
        ->and($key->verify(base64_decode(strtr($signature, '-_', '+/')), $message))->toBeTrue();

    return $keyId;
}

/**
 * What host names resolve to: the addresses listed for a name, and one public address for any
 * other.
 *
 * @param  array<string, list<string>>  $records
 */
function fakeDns(array $records = []): void
{
    app()->instance(HostResolver::class, new class($records) extends HostResolver
    {
        public function __construct(private array $records) {}

        public function resolve(string $host): array
        {
            return $this->records[$host] ?? ['93.184.216.34'];
        }
    });
}

/**
 * Where links redirect to: the one listed for a link, and nowhere for any other. A test of the
 * redirects themselves fakes the answers and calls `app()->forgetInstance(RedirectFollower::class)`.
 *
 * @param  array<string, string>  $links
 */
function fakeRedirects(array $links = []): void
{
    app()->instance(RedirectFollower::class, new class($links) extends RedirectFollower
    {
        public function __construct(private array $links) {}

        public function follow(string $url): string
        {
            return $this->links[$url] ?? $url;
        }
    });
}
