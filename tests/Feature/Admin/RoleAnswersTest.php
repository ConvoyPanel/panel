<?php

use App\Enums\Admin\AdminPermission;
use App\Models\Address;
use App\Models\AddressBlock;
use App\Models\AdminRole;
use App\Models\AnchorEnrollmentKey;
use App\Models\Backup;
use App\Models\BackupPolicy;
use App\Models\FirewallPolicy;
use App\Models\ISO;
use App\Models\NetworkInterface;
use App\Models\Provisioner;
use App\Models\Relay;
use App\Models\Server;
use App\Models\ServerDisk;
use App\Models\ServerPreset;
use App\Models\User;
use App\Models\Vlan;
use App\Models\Webhook;
use App\Services\Api\CreateApplicationTokenService;
use App\Support\Admin\AdminPermissions;
use Illuminate\Http\Request;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/*
 * A resource often names a server or a person: whose address it is, who made a key. The role that
 * may read the resource may not be one that reads servers or accounts. This asks for every page of
 * the admin area as each role, and looks for what only those permissions show.
 */

/** Values that are found nowhere else, so an answer that has one took it from the record. */
const OF_SERVER = ['external ID' => 'srv-ext-4711', 'hostname' => 'host-4711.example', 'description' => 'server-note-4711', 'tag' => 'server-tag-4711'];
const OF_OWNER = ['name' => 'Ownerina Quux', 'email' => 'ownerina@quux.example', 'external ID' => 'usr-ext-4711'];
const OF_ADMIN = ['email' => 'adminson@quux.example', 'external ID' => 'usr-ext-4712'];

beforeEach(function () {
    [$this->owner, $this->node, $this->server] = createServerModel();
    $this->admin = User::factory()->create(['is_root_admin' => true, 'name' => 'Adminson', 'email' => OF_ADMIN['email'], 'external_id' => OF_ADMIN['external ID']]);
    $this->owner->update(['name' => OF_OWNER['name'], 'email' => OF_OWNER['email'], 'external_id' => OF_OWNER['external ID']]);

    $bridge = NetworkInterface::factory()->for($this->node)->create(['is_vlan_aware' => true]);
    $this->server->update([
        'name' => 'web-4711', 'hostname' => OF_SERVER['hostname'], 'external_id' => OF_SERVER['external ID'],
        'description' => OF_SERVER['description'], 'tags' => [OF_SERVER['tag']], 'network_interface_id' => $bridge->id,
    ]);
    $block = AddressBlock::factory()->create(['base_ip' => '203.0.113.0', 'gateway' => '203.0.113.1', 'prefix_length_from' => 28]);
    $block->addressBlockGroup->networkInterfaces()->attach($bridge);
    Address::factory()->for($block, 'addressBlock')->create(['ip' => '203.0.113.5', 'server_id' => $this->server->id, 'state' => 'assigned']);
    ServerDisk::factory()->for($this->server)->create(['is_primary' => true, 'disk_index' => 0, 'interface' => 'scsi0', 'storage_id' => $this->server->storage_id]);
    Backup::factory()->for($this->server)->create(['storage_id' => $this->server->storage_id]);
    AnchorEnrollmentKey::factory()->create(['created_by' => $this->admin->id]);
    Vlan::factory()->for($bridge)->create();
    app(CreateApplicationTokenService::class)->handle($this->admin, 'script');
    $webhook = Webhook::create(['url' => 'https://a.test', 'events' => ['*'], 'secret' => Webhook::generateSecret()]);
    $image = installableImage();

    $this->parameters = [
        'server' => $this->server->uuid,
        'node' => $this->node->id,
        'user' => $this->owner->id,
        'storage' => $this->server->storage_id,
        'network_interface' => $bridge->id,
        'address_block_group' => $block->address_block_group_id,
        'address_block' => $block->id,
        'image_group' => $image->group->uuid,
        'image_definition' => $image->uuid,
        'image_version' => $image->versions()->value('uuid'),
        'iso' => ISO::factory()->create()->uuid,
        'provisioner' => Provisioner::factory()->create()->uuid,
        'relay' => Relay::factory()->create()->id,
        'server_preset' => ServerPreset::factory()->create()->uuid,
        'backup_policy' => BackupPolicy::factory()->create()->uuid,
        'firewall_policy' => FirewallPolicy::factory()->create(['applies_to_all_nodes' => true])->uuid,
        'webhook' => $webhook->uuid,
        'admin_role' => AdminRole::query()->value('id'),
    ];
    FirewallPolicy::query()->sole()->servers()->attach($this->server, ['is_exempt' => true]);

    fakeProxmox([
        '*/config' => Http::response(serverConfigFixture(['vmid' => $this->server->vmid])),
        '*/cluster/resources*' => Http::response(['data' => []]),
        '*/network*' => Http::response(['data' => []]),
    ]);
});

/**
 * Every GET of the admin area whose parameters are known, answered for this user.
 *
 * @return array<string, array{int, string}> path => status and body
 */
function answersFor(User $user): array
{
    $parameters = test()->parameters;

    return collect(Route::getRoutes()->getRoutes())
        ->filter(fn (RoutingRoute $route): bool => in_array('GET', $route->methods(), true) && Str::startsWith($route->uri(), 'api/admin/'))
        ->reject(fn (RoutingRoute $route): bool => array_diff(array_map(Str::snake(...), $route->parameterNames()), array_keys($parameters)) !== [])
        ->mapWithKeys(function (RoutingRoute $route) use ($user, $parameters) {
            $url = '/'.preg_replace_callback('/\{(\w+)\}/', fn (array $match) => $parameters[Str::snake($match[1])], $route->uri());
            $answer = test()->actingAs($user)->getJson($url);

            return [Str::after($route->uri(), 'api/admin/') => [$answer->status(), (string) $answer->getContent()]];
        })
        ->all();
}

it('asks for every page it can', function () {
    $answers = answersFor($this->admin);
    $failed = array_filter($answers, fn (array $answer): bool => $answer[0] >= 300);

    // A page that is added is looked at too, unless it's put here.
    expect(array_keys($failed))->toEqualCanonicalizing([
        'admin-roles/{admin_role}',
        'images/registry',
        'nodes/{node}/status',
        'servers/{server}/statistics',
    ])->and(count($answers) - count($failed))->toBeGreaterThan(75);

    $bodies = implode('', array_column($answers, 1));

    foreach ([...array_values(OF_SERVER), ...array_values(OF_OWNER), ...array_values(OF_ADMIN)] as $mark) {
        expect($bodies)->toContain($mark);
    }
});

it('shows a role nothing of a server or an account that it may not read', function () {
    $roles = [
        ...AdminRole::query()->where('is_superadmin', false)->get()->mapWithKeys(fn (AdminRole $role): array => [
            $role->name => User::factory()->create(['admin_role_id' => $role->id]),
        ]),
        ...collect(AdminPermission::cases())->mapWithKeys(fn (AdminPermission $permission): array => [$permission->value => operator([$permission])]),
    ];
    $shown = [];

    foreach ($roles as $name => $user) {
        $readsServers = $user->hasAdminPermission(AdminPermission::SERVERS_READ);
        $readsUsers = $user->hasAdminPermission(AdminPermission::USERS_READ);
        $hidden = [
            ...($readsServers ? [] : array_values(OF_SERVER)),
            ...($readsUsers ? [] : [OF_OWNER['email'], OF_OWNER['external ID'], ...array_values(OF_ADMIN)]),
            // Whose a server is goes with the server.
            ...($readsServers || $readsUsers ? [] : [OF_OWNER['name']]),
        ];

        foreach (answersFor($user) as $path => [$status, $body]) {
            foreach ($status < 300 ? $hidden : [] as $mark) {
                if (str_contains($body, $mark)) {
                    $shown[] = "{$name}: {$path} has {$mark}";
                }
            }
        }
    }

    expect($shown)->toBe([])->and($roles)->toHaveKeys(['Support', 'Billing', 'Network']);
});

it('refuses a role no page that its permission is for', function () {
    $reads = array_filter(AdminPermission::cases(), fn (AdminPermission $permission): bool => str_ends_with($permission->value, '.read'));
    $refused = array_filter(
        answersFor(operator(array_values($reads))),
        fn (array $answer, string $path): bool => $answer[0] === 403
            && in_array(AdminPermissions::requiredFor(Request::create("/api/admin/{$path}")), $reads, true),
        ARRAY_FILTER_USE_BOTH,
    );

    expect(array_keys($refused))->toBe([])->and(count($reads))->toBeGreaterThan(5);
});

it('says which server an address is of, and who made a key', function () {
    $network = operator([AdminPermission::NODES_READ, AdminPermission::ANCHORS_READ]);

    $this->actingAs($network)->getJson("/api/admin/nodes/{$this->node->id}/addresses")
        ->assertOk()
        ->assertJsonPath('data.0.server', ['id' => $this->server->id, 'uuid' => $this->server->uuid, 'name' => 'web-4711']);
    expect($this->getJson('/api/admin/anchors/enrollment-keys')->assertOk()->json('data.0.created_by'))
        ->toHaveKeys(['id', 'name', 'avatar_url'])->toHaveCount(3);
});

it('cuts the same for a token without the ability', function (array $abilities, bool $isWhole) {
    $server = $this->withToken(app(CreateApplicationTokenService::class)->handle(null, 'narrow', $abilities)->plainTextToken)
        ->getJson("/api/application/v1/nodes/{$this->node->id}/addresses")
        ->assertOk()
        ->json('data.0.server');

    expect(array_keys($server) === ['id', 'uuid', 'name'])->toBe(! $isWhole)
        ->and(isset($server['external_id']))->toBe($isWhole);
})->with([
    [['nodes:read'], false],
    [['nodes:read', 'servers:read'], true],
]);

it('finds no server by its owner\'s email for a role without accounts', function () {
    $search = fn (User $user, string $term) => $this->actingAs($user)->getJson('/api/admin/servers?filter[*]='.urlencode($term))->assertOk();
    $support = operator([AdminPermission::SERVERS_READ]);

    $search($support, 'quux.example')->assertJsonCount(0, 'data');
    $search($support, 'Ownerina')->assertJsonPath('data.0.match', ['field' => 'owner', 'value' => OF_OWNER['name']]);
    $search($this->admin, 'quux.example')->assertJsonPath('data.0.match.value', OF_OWNER['email']);
});
