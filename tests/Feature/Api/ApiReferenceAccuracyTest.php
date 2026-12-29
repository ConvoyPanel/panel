<?php

use App\Enums\Server\ServerFlagReason;
use App\Models\Address;
use App\Models\AddressBlock;
use App\Models\AnchorEnrollmentKey;
use App\Models\Backup;
use App\Models\BackupPolicy;
use App\Models\BackupSchedule;
use App\Models\FirewallPolicy;
use App\Models\ISO;
use App\Models\NetworkInterface;
use App\Models\Provisioner;
use App\Models\Relay;
use App\Models\ServerDisk;
use App\Models\ServerPreset;
use App\Models\Vlan;
use App\Models\Webhook;
use App\Services\Api\CreateAccountTokenService;
use App\Services\Api\CreateApplicationTokenService;
use App\Support\OpenApi\ReferenceCatalog;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\OpenApiDocument;

/*
 * A client generated from the reference reads what the API sends. Each request here is compared
 * with the document: its status, and every property of the answer.
 */

/** @param array<string, string> $requests what to GET, by the document's path */
function expectDocumented(string $api, string $prefix, array $requests): void
{
    $document = OpenApiDocument::for($api);
    $problems = [];

    foreach ($requests as $path => $url) {
        foreach ($document->problems("GET {$path}", test()->getJson($prefix.$url)) as $problem) {
            $problems[] = "GET {$path}: {$problem}";
        }
    }

    expect($problems)->toBe([]);
}

beforeEach(function (): void {
    [$this->owner, $this->node, $this->server] = createServerModel();
    $this->token = app(CreateApplicationTokenService::class)->handle(null, 'reference');

    $this->bridge = NetworkInterface::factory()->for($this->node)->create(['is_vlan_aware' => true]);
    $this->server->update(['network_interface_id' => $this->bridge->id, 'external_id' => 'whmcs-1']);
    $this->block = AddressBlock::factory()->create(['base_ip' => '203.0.113.0', 'gateway' => '203.0.113.1', 'prefix_length_from' => 28]);
    $this->block->addressBlockGroup->networkInterfaces()->attach($this->bridge);
    Address::factory()->for($this->block, 'addressBlock')->create(['ip' => '203.0.113.5', 'server_id' => $this->server->id, 'state' => 'assigned']);
    ServerDisk::factory()->for($this->server)->create(['is_primary' => true, 'disk_index' => 0, 'interface' => 'scsi0', 'storage_id' => $this->server->storage_id]);
    $this->backup = Backup::factory()->for($this->server)->create();
});

it('describes what the application API answers', function (): void {
    // The node is offline; its storages are listed without their live figures.
    Http::fake(fn () => throw new ConnectionException('node down'));
    $image = installableImage();
    $policy = BackupPolicy::factory()->create();
    $firewall = FirewallPolicy::factory()->create();
    $iso = ISO::factory()->create();
    $provisioner = Provisioner::factory()->create();
    $relay = Relay::factory()->create();
    $preset = ServerPreset::factory()->create();
    AnchorEnrollmentKey::factory()->create();
    Vlan::factory()->for($this->bridge)->create();
    $webhook = Webhook::create(['url' => 'https://a.test', 'events' => ['*'], 'secret' => Webhook::generateSecret()]);
    $webhook->deliveries()->forceCreate([
        'uuid' => (string) Str::uuid(), 'webhook_id' => $webhook->id, 'event' => 'ping', 'payload' => [], 'status' => 'pending',
    ]);
    $delivery = $webhook->deliveries()->sole();
    $this->server->update(['flagged_at' => now(), 'flag_reason' => ServerFlagReason::cases()[0], 'flag_properties' => []]);
    $this->server->bandwidthPeriods()->create(['started_at' => now()->subMonths(2), 'ended_at' => now()->subMonth(), 'usage' => 5, 'limit' => -1]);
    app(CreateAccountTokenService::class)->handle($this->owner, 'mine');

    $server = "/servers/{$this->server->uuid}";
    $node = "/nodes/{$this->node->id}";
    $group = "/address-block-groups/{$this->block->address_block_group_id}";
    $images = "/image-groups/{$image->group->uuid}";

    $this->withToken($this->token->plainTextToken);
    expectDocumented('default', '/api/application/v1', [
        '/servers' => '/servers',
        '/servers/{server}' => $server,
        '/servers/{server}/addresses' => "{$server}/addresses",
        '/servers/{server}/backups' => "{$server}/backups",
        '/servers/{server}/disks' => "{$server}/disks",
        '/servers/{server}/port-forwards' => "{$server}/port-forwards",
        '/servers/{server}/subusers' => "{$server}/subusers",
        '/servers/tags' => '/servers/tags',
        '/servers/bandwidth' => '/servers/bandwidth',
        '/servers/{server}/bandwidth' => "{$server}/bandwidth",
        '/server-presets' => '/server-presets',
        '/server-presets/{server_preset}' => "/server-presets/{$preset->uuid}",
        '/users' => '/users',
        '/users/{user}' => "/users/{$this->owner->id}",
        '/users/{user}/api-keys' => "/users/{$this->owner->id}/api-keys",
        '/users/{user}/ssh-keys' => "/users/{$this->owner->id}/ssh-keys",
        '/users/{user}/passkeys' => "/users/{$this->owner->id}/passkeys",
        '/users/{user}/sessions' => "/users/{$this->owner->id}/sessions",
        '/users/{user}/oauth-connections' => "/users/{$this->owner->id}/oauth-connections",
        '/nodes' => '/nodes',
        '/nodes/tags' => '/nodes/tags',
        '/nodes/updates' => '/nodes/updates',
        '/nodes/{node}' => $node,
        '/nodes/{node}/addresses' => "{$node}/addresses",
        '/nodes/{node}/network-interfaces' => "{$node}/network-interfaces",
        '/nodes/{node}/network-interfaces/{network_interface}/vlans' => "{$node}/network-interfaces/{$this->bridge->id}/vlans",
        '/nodes/{node}/storages' => "{$node}/storages",
        '/nodes/{node}/vmids' => "{$node}/vmids",
        '/storages' => '/storages',
        '/storages/{storage}/consumers' => "/storages/{$this->server->storage_id}/consumers",
        '/address-block-groups' => '/address-block-groups',
        '/address-block-groups/summary' => '/address-block-groups/summary',
        '/address-block-groups/{address_block_group}' => $group,
        '/address-block-groups/{address_block_group}/nodes' => "{$group}/nodes",
        '/address-block-groups/{address_block_group}/address-blocks' => "{$group}/address-blocks",
        '/address-block-groups/{address_block_group}/address-blocks/{address_block}' => "{$group}/address-blocks/{$this->block->id}",
        '/address-block-groups/{address_block_group}/address-blocks/{address_block}/addresses' => "{$group}/address-blocks/{$this->block->id}/addresses",
        '/address-block-groups/{address_block_group}/address-blocks/{address_block}/addresses/map' => "{$group}/address-blocks/{$this->block->id}/addresses/map",
        '/image-groups' => '/image-groups',
        '/image-groups/{image_group}' => $images,
        '/image-groups/{image_group}/images' => "{$images}/images",
        '/image-groups/{image_group}/images/{image_definition}' => "{$images}/images/{$image->uuid}",
        '/image-groups/{image_group}/images/{image_definition}/versions' => "{$images}/images/{$image->uuid}/versions",
        '/images/schema' => '/images/schema',
        '/isos' => '/isos',
        '/isos/{iso}' => "/isos/{$iso->uuid}",
        '/provisioners' => '/provisioners',
        '/provisioners/{provisioner}' => "/provisioners/{$provisioner->uuid}",
        '/provisioners/{provisioner}/images' => "/provisioners/{$provisioner->uuid}/images",
        '/backup-policies' => '/backup-policies',
        '/backup-policies/{backup_policy}' => "/backup-policies/{$policy->uuid}",
        '/firewall-policies' => '/firewall-policies',
        '/firewall-policies/{firewall_policy}' => "/firewall-policies/{$firewall->uuid}",
        '/webhooks' => '/webhooks',
        '/webhooks/events' => '/webhooks/events',
        '/webhooks/{webhook}' => "/webhooks/{$webhook->uuid}",
        '/webhooks/{webhook}/deliveries' => "/webhooks/{$webhook->uuid}/deliveries",
        '/webhooks/{webhook}/deliveries/{delivery}' => "/webhooks/{$webhook->uuid}/deliveries/{$delivery->uuid}",
        '/audit-logs' => '/audit-logs',
        '/admin-roles' => '/admin-roles',
        '/relays' => '/relays',
        '/relays/{relay}' => "/relays/{$relay->id}",
        '/anchors/enrollment-keys' => '/anchors/enrollment-keys',
        '/anchors/panel-key' => '/anchors/panel-key',
        '/overview' => '/overview',
        '/version' => '/version',
        '/settings/account' => '/settings/account',
        '/settings/anchor' => '/settings/anchor',
        '/settings/bandwidth' => '/settings/bandwidth',
        '/settings/mail' => '/settings/mail',
        '/settings/oauth' => '/settings/oauth',
        '/settings/permissions' => '/settings/permissions',
        '/settings/telemetry' => '/settings/telemetry',
        '/settings/telemetry/report' => '/settings/telemetry/report',
    ]);
});

it('describes what the client API answers', function (): void {
    BackupSchedule::factory()->for($this->server)->create();
    $server = "/servers/{$this->server->uuid}";

    $this->withToken(app(CreateAccountTokenService::class)->handle($this->owner, 'mine')->plainTextToken);
    expectDocumented('client', '/api/client/v1', [
        '/user' => '/user',
        '/servers' => '/servers',
        '/servers/{server}' => $server,
        '/servers/{server}/addresses' => "{$server}/addresses",
        '/servers/{server}/audit-logs' => "{$server}/audit-logs",
        '/servers/{server}/backups' => "{$server}/backups",
        '/servers/{server}/backup-schedules' => "{$server}/backup-schedules",
        '/servers/{server}/bandwidth' => "{$server}/bandwidth",
        '/servers/{server}/firewall/policies' => "{$server}/firewall/policies",
        '/servers/{server}/port-forwards' => "{$server}/port-forwards",
        '/servers/{server}/subusers' => "{$server}/subusers",
        '/servers/{server}/settings/image-groups' => "{$server}/settings/image-groups",
    ]);
});

it('describes what is read from the node', function (string $api, string $prefix): void {
    fakeProxmox([
        '*/config' => Http::response(serverConfigFixture(['vmid' => $this->server->vmid])),
        '*/status/current' => Http::response(['data' => serverStateFixture()]),
        '*/agent/get-fsinfo' => Http::response(['data' => ['result' => [
            ['name' => 'sda1', 'mountpoint' => '/', 'type' => 'ext4', 'used-bytes' => 1024, 'total-bytes' => 4096, 'disk' => []],
        ]]]),
        '*/firewall/options' => Http::response(['data' => ['enable' => 1, 'policy_in' => 'ACCEPT', 'policy_out' => 'ACCEPT']]),
        '*/firewall/rules' => Http::response(['data' => [
            ['pos' => 0, 'type' => 'in', 'action' => 'ACCEPT', 'enable' => 1, 'proto' => 'tcp', 'dport' => '22', 'digest' => 'abc'],
        ]]),
        '*/firewall/refs' => Http::response(['data' => [['type' => 'ipset', 'name' => 'office', 'ref' => '+office', 'comment' => 'Office']]]),
        '*/cluster/firewall/macros' => Http::response(['data' => [['macro' => 'SSH', 'descr' => 'Secure Shell traffic']]]),
        '*/firewall/log*' => Http::response(['data' => [['n' => 1, 't' => '100 6 tap100i0-IN 24/Dec/2026:12:00:00 +0000 DROP: IN=fwbr100i0']]]),
        '*/rrddata*' => Http::response(['data' => [['time' => 1766577600, 'cpu' => 0.1, 'maxcpu' => 2, 'mem' => 1024, 'maxmem' => 2048, 'netin' => 1.5, 'netout' => 2, 'diskread' => 0, 'diskwrite' => 0]]]),
    ]);
    $server = "/servers/{$this->server->uuid}";
    $token = $api === 'default' ? $this->token : app(CreateAccountTokenService::class)->handle($this->owner, 'mine');
    $paths = collect([
        'state', 'resources', 'statistics', 'deployment', 'firewall/options', 'firewall/rules', 'firewall/refs', 'firewall/macros', 'firewall/log',
        'settings/reinstall', 'settings/network', 'settings/auth', 'settings/hardware/storage', 'settings/hardware/serial-console',
        'settings/hardware/display-console', 'settings/hardware/isos', 'settings/hardware/media',
        ...($api === 'default' ? ['settings/hardware', 'migration'] : ['host-keys']),
    ])->mapWithKeys(fn (string $path) => ["/servers/{server}/{$path}" => "{$server}/{$path}".($path === 'statistics' ? '?from=hour' : '')]);

    $this->withToken($token->plainTextToken);
    expectDocumented($api, $prefix, $paths->all());
})->with([
    'application' => ['default', '/api/application/v1'],
    'client' => ['client', '/api/client/v1'],
]);

it('describes a field with keys of its own as an object', function (): void {
    $schemas = OpenApiDocument::for()->spec['components']['schemas'];

    expect([
        $schemas['ImageDefinitionRequest']['properties']['hardware'],
        $schemas['ImageVersionRequest']['properties']['disks']['items']['properties']['options'],
        $schemas['StoreServerRequest']['properties']['provisioner_fields'],
        $schemas['ReinstallServerRequest']['properties']['provisioner_fields'],
    ])->each(fn ($schema) => $schema
        ->type->toContain('object')
        ->additionalProperties->toBe(['type' => 'string']));
});

it('answers what the reference says when something is created', function (): void {
    $document = OpenApiDocument::for();
    $this->withToken($this->token->plainTextToken);

    $requests = [
        'POST /users' => ['/users', ['name' => 'Ann', 'email' => 'ann@example.com', 'password' => 'Correct-Horse-9']],
        'POST /webhooks' => ['/webhooks', ['url' => 'https://example.com/hook', 'events' => ['*']]],
        'POST /users/{user}/generate-sso-token' => ["/users/{$this->owner->id}/generate-sso-token", []],
        'POST /address-block-groups' => ['/address-block-groups', ['name' => 'Pool']],
        'POST /firewall-policies' => ['/firewall-policies', [
            'name' => 'No mail', 'applies_to_all_nodes' => true, 'node_tags' => [], 'server_tags' => [],
            'rules' => [['direction' => 'out', 'action' => 'DROP', 'protocol' => 'tcp', 'destination_port' => '25']],
        ]],
    ];

    foreach ($requests as $operation => [$url, $body]) {
        expect($document->problems($operation, $this->postJson('/api/application/v1'.$url, $body)->assertSuccessful()))->toBe([], $operation);
    }

    // Without a password the answer also has the invite.
    expect($document->problems('POST /users', $this->postJson('/api/application/v1/users', ['name' => 'Bob', 'email' => 'bob@example.com'])))->toBe([]);
});

/*
 * The names come from the controllers, so a list that builds them some other way would be missing
 * from the reference. Ask each list for a sort and a filter it doesn't have: the error names the
 * ones it does.
 */
it('names every filter and sort a list takes', function (string $api, string $prefix): void {
    $webhook = Webhook::create(['url' => 'https://a.test', 'events' => ['*'], 'secret' => Webhook::generateSecret()]);
    $group = installableImage()->group;
    $token = $api === 'default' ? $this->token : app(CreateAccountTokenService::class)->handle($this->owner, 'mine');
    $ids = [
        '{server}' => $this->server->uuid,
        '{node}' => $this->node->id,
        '{webhook}' => $webhook->uuid,
        '{image_group}' => $group->uuid,
        '{address_block_group}' => $this->block->address_block_group_id,
        '{address_block}' => $this->block->id,
    ];
    $missing = [];
    $lists = 0;

    foreach (OpenApiDocument::for($api)->operations() as $operation => $documented) {
        $query = collect($documented['parameters'] ?? [])->where('in', 'query')->keyBy('name');
        $names = $query->keys()->filter(fn (string $name) => str_starts_with($name, 'filter['));

        if (! $query->has('sort') && $names->isEmpty()) {
            continue;
        }

        $url = $prefix.strtr(Str::after($operation, 'GET '), $ids);
        $lists++;

        foreach (['sort' => 'sort=nothing', 'filter' => 'filter[nothing]=1'] as $kind => $wrong) {
            $message = (string) $this->withToken($token->plainTextToken)->getJson("{$url}?{$wrong}")->json('message');

            preg_match('/Allowed '.$kind.'\(s\) are `(.*)`/', $message, $match);

            foreach (array_filter(explode(', ', $match[1] ?? '')) as $allowed) {
                $isDocumented = $kind === 'sort'
                    ? str_contains($query->get('sort')['description'] ?? '', "`{$allowed}`")
                    : $query->has("filter[{$allowed}]");

                if (! $isDocumented) {
                    $missing[] = "{$operation} {$kind} {$allowed}";
                }
            }
        }
    }

    expect($missing)->toBe([])->and($lists)->toBeGreaterThan(3);
})->with([
    'application' => ['default', '/api/application/v1'],
    'client' => ['client', '/api/client/v1'],
]);

it('refuses a filter, sort or include a list does not have, on every list', function (string $api, string $prefix): void {
    config(['convoy.api.rate_limit' => 0]);
    Http::fake([
        '*/config*' => Http::response(serverConfigFixture()),
        '*' => Http::response(['data' => []]),
    ]);
    $this->withToken(($api === 'default' ? $this->token : app(CreateAccountTokenService::class)->handle($this->owner, 'mine'))->plainTextToken);
    $image = installableImage();
    $ids = [
        '{server}' => $this->server->uuid,
        '{node}' => $this->node->id,
        '{network_interface}' => $this->bridge->id,
        '{storage}' => $this->server->storage_id,
        '{user}' => $this->owner->id,
        '{webhook}' => Webhook::create(['url' => 'https://a.test', 'events' => ['*'], 'secret' => Webhook::generateSecret()])->uuid,
        '{image_group}' => $image->group->uuid,
        '{image_definition}' => $image->uuid,
        '{provisioner}' => Provisioner::factory()->create()->uuid,
        '{address_block_group}' => $this->block->address_block_group_id,
        '{address_block}' => $this->block->id,
    ];
    $required = ['GET /servers/{server}/statistics' => 'from=hour&'];
    $document = OpenApiDocument::for($api);
    $problems = [];
    $lists = 0;

    foreach ($document->operations() as $operation => $documented) {
        $answer = $document->resolve($documented['responses']['200'] ?? [])['content']['application/json']['schema'] ?? [];
        $data = $document->resolve($document->resolve($answer)['properties']['data'] ?? []);

        if (! str_starts_with($operation, 'GET ') || ($data['type'] ?? null) !== 'array') {
            continue;
        }

        $url = $prefix.strtr(Str::after($operation, 'GET '), $ids);
        expect($url)->not->toContain('{', 'Say what goes there in $ids.');
        $lists++;

        foreach (['filter[nothing]=1' => 'filter.nothing', 'filter[nothing][]=1' => 'filter.nothing', 'sort=nothing' => 'sort', 'include=nothing' => 'include'] as $query => $name) {
            $answer = $this->getJson("{$url}?".($required[$operation] ?? '').$query);

            // Named as `filter` alone by an endpoint that takes none.
            $isNamed = array_intersect([$name, Str::before($name, '.')], array_keys($answer->json('errors') ?? [])) !== [];

            if ($answer->status() !== 422 || $answer->json('code') !== 'unknown_parameter' || ! $isNamed) {
                $problems[] = "{$operation}: answers {$answer->status()} to {$query}: ".Str::limit((string) $answer->getContent(), 150);
            }
        }
    }

    expect($problems)->toBe([])->and($lists)->toBeGreaterThan(8);
})->with([
    'application' => ['default', '/api/application/v1'],
    'client' => ['client', '/api/client/v1'],
]);

it('names every endpoint, and describes none with a note about the code', function (string $api): void {
    $document = OpenApiDocument::for($api);

    expect(collect($document->operations())->filter(fn (array $operation) => blank($operation['summary'] ?? null))->keys()->all())->toBe([]);

    foreach (array_intersect_key(ReferenceCatalog::OPERATIONS, $document->operations()) as $endpoint => [$summary]) {
        expect($document->operations()[$endpoint]['summary'])->toBe($summary);
    }

    $internal = [];
    $spec = $document->spec;
    array_walk_recursive($spec, function (mixed $value, string|int $key) use (&$internal): void {
        if ($key === 'description' && preg_match('/\{@|::|->|\(\)|\bUI\b|[a-z](?:Controller|Service|Request)\b/', (string) $value)) {
            $internal[] = $value;
        }
    });

    expect($internal)->toBe([]);
})->with(['default', 'client']);

it('takes a field under the name it answers with', function (string $api): void {
    $document = OpenApiDocument::for($api);
    $names = function (array $schema, array $seen = []) use (&$names, $document): array {
        $ref = $schema['$ref'] ?? null;

        if ($ref !== null && in_array($ref, $seen, true)) {
            return [];
        }

        $schema = $document->resolve($schema);
        $inside = [...($schema['properties'] ?? []), ...($schema['anyOf'] ?? []), ...(isset($schema['items']) ? [$schema['items']] : [])];

        return array_unique(array_merge(
            array_keys($schema['properties'] ?? []),
            ...array_map(fn (array $part) => $names($part, array_filter([...$seen, $ref])), array_values($inside)),
        ));
    };
    $sent = $answered = [];

    foreach ($document->operations() as $operation) {
        foreach ($operation['requestBody']['content'] ?? [] as $content) {
            $sent = [...$sent, ...$names($content['schema'])];
        }

        foreach ($operation['responses'] as $status => $response) {
            if ((int) $status < 300 && isset($response['content']['application/json']['schema'])) {
                $answered = [...$answered, ...$names($response['content']['application/json']['schema'])];
            }
        }
    }

    // Sent alone is fine, such as a password. `enabled` for what is answered as `is_enabled` isn't.
    $renamed = array_filter(array_diff($sent, $answered), fn (string $name) => array_intersect(["is_{$name}", "has_{$name}", Str::after($name, 'is_')], $answered) !== []);

    expect($sent)->not->toBeEmpty()->and(array_values($renamed))->toBe([]);
})->with(['default', 'client']);

it('has no text for an endpoint or a field that is gone', function (): void {
    $documents = [OpenApiDocument::for(), OpenApiDocument::for('client')];
    $endpoints = array_merge(...array_map(fn (OpenApiDocument $document) => array_keys($document->operations()), $documents));
    $fields = [];

    $walk = function (array $schema, string $at) use (&$walk, &$fields): void {
        $fields[] = $at;
        isset($schema['items']) && $walk($schema['items'], $at);

        foreach ($schema['properties'] ?? [] as $name => $property) {
            $walk($property, "{$at}.{$name}");
        }
    };

    foreach ($documents as $document) {
        foreach ($document->spec['components']['schemas'] as $name => $schema) {
            $walk($schema, Str::afterLast($name, '.'));
        }
    }

    expect(array_values(array_diff(array_keys(ReferenceCatalog::OPERATIONS), $endpoints)))->toBe([])
        ->and(array_values(array_diff(array_keys(ReferenceCatalog::FIELDS), $fields)))->toBe([]);
});
