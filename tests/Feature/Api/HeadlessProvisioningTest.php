<?php

use App\Enums\Server\DeploymentType;
use App\Models\NetworkInterface;
use App\Models\Node;
use App\Models\Relay;
use App\Models\Server;
use App\Models\ServerDisk;
use App\Models\ServerPreset;
use App\Models\Storage;
use App\Models\User;
use App\Services\Api\CreateApplicationTokenService;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use phpseclib3\Crypt\EC;

/**
 * What an integration needs to create servers and accounts on its own: ids it can find them
 * by again, retries that do not double up, and placement it does not have to work out.
 */
beforeEach(function (): void {
    Http::fake([
        '*/api2/json/cluster/nextid*' => Http::response(['data' => 12345]),
        // No guests yet, so the first VMID is nextid's.
        '*/api2/json/cluster/resources*' => Http::response(['data' => []]),
        // No live storage report, so the disk-space checks fail open.
        '*/api2/json/nodes/*/storage' => Http::response(['data' => []]),
        '*' => Http::response(['data' => 'dummy-upid']),
    ]);
    Bus::fake();

    $admin = User::factory()->create(['is_root_admin' => true]);
    $this->token = app(CreateApplicationTokenService::class)->handle($admin, 'billing')->plainTextToken;
    $this->owner = User::factory()->create();
});

function provisioningPayload(array $overrides = [], array $limits = []): array
{
    return array_replace([
        'user_id' => test()->owner->id,
        'hostname' => 'web-1',
        'name' => 'Web 1',
        'deferred_os_selection' => true,
        'should_start_on_completion' => false,
        'limits' => array_replace([
            'cpu' => 2,
            'memory' => 2 * 1024 * 1024 * 1024,
            'disk' => 20 * 1024 * 1024 * 1024,
            'bandwidth' => -1,
            'addresses_ipv4_count' => 0,
            'addresses_ipv6_count' => 0,
            'backups' => ['count' => -1, 'size' => -1],
        ], $limits),
    ], $overrides);
}

function nodeWithParts(array $attributes = []): Node
{
    $node = Node::factory()->create($attributes);
    $node->storages()->attach(Storage::factory()->create());
    NetworkInterface::factory()->for($node)->create();

    return $node;
}

it('refuses a disk that is not a whole number of GiB', function (array $limits, string $field): void {
    $node = nodeWithParts();

    $this->withToken($this->token)
        ->postJson('/api/application/v1/servers', provisioningPayload(['node_id' => $node->id], $limits))
        ->assertUnprocessable()
        ->assertJsonValidationErrors($field);
})->with([
    'MiB instead of bytes' => [['disk' => 20480], 'limits.disk'],
    'half a GiB more' => [['disk' => 21 * 512 * 1024 ** 2], 'limits.disk'],
    'a data disk in GiB' => [['disks' => [['storage_id' => 1, 'size' => 50]]], 'limits.disks.0.size'],
]);

describe('external ids', function (): void {
    it('stores a server external id and finds the server by it', function (): void {
        $node = nodeWithParts();

        $this->withToken($this->token)
            ->postJson('/api/application/v1/servers', provisioningPayload(['node_id' => $node->id, 'external_id' => 'whmcs-42']))
            ->assertCreated()
            ->assertJsonPath('data.external_id', 'whmcs-42');

        $this->withToken($this->token)
            ->getJson('/api/application/v1/servers?filter[external_id]=whmcs-42')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.external_id', 'whmcs-42');
    });

    it('refuses a second server with the same external id', function (): void {
        $node = nodeWithParts();
        Server::factory()->for($node)->create(['external_id' => 'whmcs-42']);

        $this->withToken($this->token)
            ->postJson('/api/application/v1/servers', provisioningPayload(['node_id' => $node->id, 'external_id' => 'whmcs-42']))
            ->assertJsonValidationErrorFor('external_id');
    });

    it('hides a server external id from its owner', function (): void {
        $node = nodeWithParts();
        $server = Server::factory()->for($node)->for($this->owner)->create(['external_id' => 'whmcs-42']);

        $this->actingAs($this->owner)
            ->getJson("/api/client/v1/servers/{$server->uuid}")
            ->assertOk()
            ->assertJsonPath('data.external_id', null);
    });

    it('stores, filters and updates a user external id', function (): void {
        $this->withToken($this->token)
            ->postJson('/api/application/v1/users', [
                'name' => 'Ada',
                'email' => 'ada@example.test',
                'external_id' => 'client-7',
            ])
            ->assertSuccessful();

        $user = User::query()->where('email', 'ada@example.test')->sole();
        expect($user->external_id)->toBe('client-7');

        $this->withToken($this->token)
            ->getJson('/api/application/v1/users?filter[external_id]=client-7')
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.external_id', 'client-7');

        // Left alone when an update does not mention it.
        $this->withToken($this->token)
            ->putJson("/api/application/v1/users/{$user->id}", ['name' => 'Ada L', 'email' => 'ada@example.test'])
            ->assertOk()
            ->assertJsonPath('data.external_id', 'client-7');

        $this->withToken($this->token)
            ->putJson("/api/application/v1/users/{$user->id}", ['name' => 'Ada L', 'email' => 'ada@example.test', 'external_id' => null])
            ->assertOk()
            ->assertJsonPath('data.external_id', null);
    });
});

describe('idempotency keys', function (): void {
    it('replays the first response to a retried create', function (): void {
        $key = (string) Str::uuid();

        $first = $this->withToken($this->token)->withHeader('Idempotency-Key', $key)
            ->postJson('/api/application/v1/relays', ['name' => 'fra', 'public_url' => 'https://fra.example.com'])
            ->assertCreated();

        $second = $this->withToken($this->token)->withHeader('Idempotency-Key', $key)
            ->postJson('/api/application/v1/relays', ['name' => 'fra', 'public_url' => 'https://fra.example.com'])
            ->assertCreated()
            ->assertHeader('Idempotent-Replayed', 'true');

        expect($second->json())->toBe($first->json())
            ->and(Relay::query()->where('name', 'fra')->count())->toBe(1);
    });

    it('refuses a key reused for a different request', function (): void {
        $key = (string) Str::uuid();

        $this->withToken($this->token)->withHeader('Idempotency-Key', $key)
            ->postJson('/api/application/v1/relays', ['name' => 'fra', 'public_url' => 'https://fra.example.com'])
            ->assertCreated();

        $this->withToken($this->token)->withHeader('Idempotency-Key', $key)
            ->postJson('/api/application/v1/relays', ['name' => 'ams', 'public_url' => 'https://ams.example.com'])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'idempotency_key_reused');
    });

    it('counts the query string as part of the request', function (): void {
        $body = ['name' => 'fra', 'public_url' => 'https://fra.example.com'];

        $this->withToken($this->token)->withHeader('Idempotency-Key', 'k1')
            ->postJson('/api/application/v1/relays', $body)
            ->assertCreated();
        $this->withToken($this->token)->withHeader('Idempotency-Key', 'k1')
            ->postJson('/api/application/v1/relays?foo=bar', $body)
            ->assertUnprocessable()
            ->assertJsonPath('code', 'idempotency_key_reused');
    });

    it('does not remember a request that failed', function (): void {
        $key = (string) Str::uuid();

        $this->withToken($this->token)->withHeader('Idempotency-Key', $key)
            ->postJson('/api/application/v1/relays', [])
            ->assertUnprocessable();

        // Same key, corrected body: the failed attempt did nothing, so this one runs.
        $this->withToken($this->token)->withHeader('Idempotency-Key', $key)
            ->postJson('/api/application/v1/relays', ['name' => 'fra', 'public_url' => 'https://fra.example.com'])
            ->assertCreated()
            ->assertHeaderMissing('Idempotent-Replayed');
    });

    it('keeps keys apart between tokens', function (): void {
        $admin = User::factory()->create(['is_root_admin' => true]);
        $other = app(CreateApplicationTokenService::class)->handle($admin, 'other')->plainTextToken;

        $this->withToken($this->token)->withHeader('Idempotency-Key', 'shared')
            ->postJson('/api/application/v1/relays', ['name' => 'fra', 'public_url' => 'https://fra.example.com'])
            ->assertCreated();

        // The test client keeps the first request's resolved user; a real second client would not.
        $this->app['auth']->forgetGuards();

        $this->withToken($other)->withHeader('Idempotency-Key', 'shared')
            ->postJson('/api/application/v1/relays', ['name' => 'ams', 'public_url' => 'https://ams.example.com'])
            ->assertCreated()
            ->assertHeaderMissing('Idempotent-Replayed');
    });
});

it('creates a server with tags of its own', function (): void {
    $node = nodeWithParts();

    $this->withToken($this->token)
        ->postJson('/api/application/v1/servers', provisioningPayload(['node_id' => $node->id, 'tags' => ['noMail']]))
        ->assertCreated()
        ->assertJsonPath('data.tags', ['nomail']);

    expect(Server::query()->sole()->tags)->toBe(['nomail']);
});

describe('placement', function (): void {
    it('picks the emptiest node carrying the tags, with its storage and bridge', function (): void {
        $busy = nodeWithParts(['tags' => ['fra', 'nvme']]);
        Server::factory()->for($busy)->create(['memory' => 60 * 1024 * 1024 * 1024]);
        $idle = nodeWithParts(['tags' => ['fra', 'nvme']]);
        nodeWithParts(['tags' => ['ams', 'nvme']]);

        $this->withToken($this->token)
            ->postJson('/api/application/v1/servers', provisioningPayload(['node_tags' => ['FRA', 'nvme']]))
            ->assertCreated()
            ->assertJsonPath('data.node_id', $idle->id);

        $server = Server::query()->latest('id')->first();
        expect($server->storage_id)->toBe($idle->storages()->first()->id)
            ->and($server->network_interface_id)->toBe($idle->networkInterfaces()->first()->id);
    });

    it('picks from every node when the tag list is empty', function (): void {
        $node = nodeWithParts();

        $this->withToken($this->token)
            ->postJson('/api/application/v1/servers', provisioningPayload(['node_tags' => []]))
            ->assertCreated()
            ->assertJsonPath('data.node_id', $node->id);
    });

    it('reports a missing group once, and only what the request has to have', function (): void {
        $errors = fn (array $body) => array_keys($this->withToken($this->token)
            ->postJson('/api/application/v1/servers', $body)
            ->assertUnprocessable()
            ->json('errors'));
        $payload = provisioningPayload(['node_tags' => []]);

        expect($errors([...$payload, 'limits' => null]))->toBe(['limits'])
            ->and($errors(Arr::except($payload, 'limits')))->toBe(['limits'])
            ->and($errors([...$payload, 'limits' => ['cpu' => 1]]))->toBe(['limits.memory', 'limits.disk', 'limits.bandwidth', 'limits.backups'])
            // Storage and network are the panel's to pick, a node isn't without tags.
            ->and($errors([...Arr::except($payload, 'node_tags'), 'limits' => ['cpu' => 1]]))->toContain('node_id')->not->toContain('storage_id', 'limits.network_interface_id');
    });

    it('names a nested field as the request does', function (): void {
        $payload = provisioningPayload(['node_tags' => []]);
        Arr::set($payload, 'limits.speed_limit', 'fast');

        $this->withToken($this->token)->postJson('/api/application/v1/servers', $payload)
            ->assertJsonValidationErrors(['limits.speed_limit' => 'The limits.speed_limit must be an integer.']);
    });

    it('says so when no node with the tags has room', function (): void {
        nodeWithParts(['tags' => ['fra'], 'cpu_count' => 1]);
        nodeWithParts(['tags' => ['ams']]);

        $this->withToken($this->token)
            ->postJson('/api/application/v1/servers', provisioningPayload(['node_tags' => ['fra']]))
            ->assertJsonValidationErrors(['node_tags' => "doesn't have enough free vCPUs."])
            ->assertJsonMissingValidationErrors(['node_id', 'storage_id', 'limits.network_interface_id']);
    });

    it('fills in the storage and bridge for a named node', function (): void {
        $node = nodeWithParts();

        $this->withToken($this->token)
            ->postJson('/api/application/v1/servers', provisioningPayload(['node_id' => $node->id]))
            ->assertCreated();

        expect(Server::query()->latest('id')->first()->storage_id)->toBe($node->storages()->first()->id);
    });
});

describe('presets', function (): void {
    it('fills in the limits a create leaves out', function (): void {
        $node = nodeWithParts();
        $preset = ServerPreset::factory()->create([
            'settings' => [
                'node_id' => $node->id,
                'limits' => [
                    'cpu' => 4,
                    'memory' => 4 * 1024 ** 3,
                    'disk' => 40 * 1024 ** 3,
                    'bandwidth' => -1,
                    'backups' => ['count' => 3, 'size' => 10 * 1024 ** 3],
                    'speed_limit' => 100_000_000,
                ],
            ],
        ]);

        $payload = provisioningPayload(['server_preset_uuid' => $preset->uuid]);
        unset($payload['limits']);
        $payload['limits'] = ['addresses_ipv4_count' => 0, 'addresses_ipv6_count' => 0, 'cpu' => 2];

        $this->withToken($this->token)
            ->postJson('/api/application/v1/servers', $payload)
            ->assertCreated()
            ->assertJsonPath('data.node_id', $node->id);

        $server = Server::query()->latest('id')->first();
        expect($server->cpu)->toBe(2) // the request wins
            ->and($server->memory)->toBe(4096 * 1024 * 1024)
            ->and($server->disk)->toBe(40960 * 1024 * 1024)
            ->and($server->backup_count_limit)->toBe(3)
            ->and($server->backup_size_limit)->toBe(10240 * 1024 * 1024)
            ->and($server->speed_limit)->toBe(100_000_000);
    });

    it('places a server on a node carrying the preset tags', function (): void {
        nodeWithParts(['tags' => ['ams']]);
        $fra = nodeWithParts(['tags' => ['fra']]);
        $preset = ServerPreset::factory()->create(['settings' => ['node_tags' => ['fra']]]);

        $this->withToken($this->token)
            ->postJson('/api/application/v1/servers', provisioningPayload(['server_preset_uuid' => $preset->uuid]))
            ->assertCreated()
            ->assertJsonPath('data.node_id', $fra->id);
    });

    it('gives a server the preset tags unless the request names its own', function (): void {
        nodeWithParts(['tags' => ['fra']]);
        $preset = ServerPreset::factory()->create(['settings' => ['node_tags' => ['fra'], 'tags' => ['nomail']]]);
        $create = fn (array $extra) => $this->withToken($this->token)
            ->postJson('/api/application/v1/servers', provisioningPayload(['server_preset_uuid' => $preset->uuid, ...$extra]))
            ->assertCreated();

        $create([]);
        expect(Server::query()->latest('id')->first()->tags)->toBe(['nomail']);

        $create(['tags' => ['managed']]);
        expect(Server::query()->latest('id')->first()->tags)->toBe(['managed']);
    });

    it('lets a node named in the request win over the preset tags', function (): void {
        $ams = nodeWithParts(['tags' => ['ams']]);
        nodeWithParts(['tags' => ['fra']]);
        $preset = ServerPreset::factory()->create(['settings' => ['node_tags' => ['fra']]]);

        $this->withToken($this->token)
            ->postJson('/api/application/v1/servers', provisioningPayload(['server_preset_uuid' => $preset->uuid, 'node_id' => $ams->id]))
            ->assertCreated()
            ->assertJsonPath('data.node_id', $ams->id);
    });
});

describe('node and storage limits', function (): void {
    it('creates nothing on a node that is not taking servers', function (): void {
        $closed = nodeWithParts(['tags' => ['fra'], 'is_accepting_servers' => false]);

        $this->withToken($this->token)
            ->postJson('/api/application/v1/servers', provisioningPayload(['node_id' => $closed->id]))
            ->assertJsonValidationErrors(['node_id' => "This node isn't taking new servers."]);

        $this->withToken($this->token)
            ->postJson('/api/application/v1/servers', provisioningPayload(['node_tags' => ['fra']]))
            ->assertJsonValidationErrorFor('node_tags');

        $open = nodeWithParts(['tags' => ['fra']]);

        $this->withToken($this->token)
            ->postJson('/api/application/v1/servers', provisioningPayload(['node_tags' => ['fra']]))
            ->assertCreated()
            ->assertJsonPath('data.node_id', $open->id);
    });

    it('holds a node to its vCPU overallocation', function (): void {
        $node = nodeWithParts(['cpu_count' => 4, 'cpu_overallocate' => 50]);
        Server::factory()->for($node)->create(['cpu' => 4]);

        // 4 threads at 50% is 6 vCPUs, and 4 are handed out.
        $this->withToken($this->token)
            ->postJson('/api/application/v1/servers', provisioningPayload(['node_id' => $node->id], ['cpu' => 3]))
            ->assertJsonValidationErrors(['limits.cpu' => 'The node has handed out all the vCPUs its overallocation allows.']);

        $this->withToken($this->token)
            ->postJson('/api/application/v1/servers', provisioningPayload(['node_id' => $node->id], ['cpu' => 2]))
            ->assertCreated();
    });

    it('leaves vCPUs unlimited on a node with no overallocation set', function (): void {
        $node = nodeWithParts(['cpu_count' => 4]);
        Server::factory()->for($node)->create(['cpu' => 40]);

        $this->withToken($this->token)
            ->postJson('/api/application/v1/servers', provisioningPayload(['node_id' => $node->id], ['cpu' => 4]))
            ->assertCreated();
    });

    it('holds a storage to its overallocation, which live free space does not show on thin storage', function (): void {
        $gib = 1024 * 1024 * 1024;
        $node = Node::factory()->create();
        $storage = Storage::factory()->create(['size' => 100 * $gib, 'overallocate' => 20]);
        $node->storages()->attach($storage);
        NetworkInterface::factory()->for($node)->create();
        ServerDisk::factory()->create(['storage_id' => $storage->id, 'size' => 110 * $gib]);

        // 100 GiB at 20% is 120 GiB, and 110 GiB is handed out.
        $this->withToken($this->token)
            ->postJson('/api/application/v1/servers', provisioningPayload(
                ['node_id' => $node->id, 'storage_id' => $storage->id],
                ['disk' => 20 * $gib],
            ))
            ->assertJsonValidationErrors(['limits.disk' => "The storage \"{$storage->name}\" has handed out all the disk its overallocation allows."]);

        $this->withToken($this->token)
            ->postJson('/api/application/v1/servers', provisioningPayload(
                ['node_id' => $node->id, 'storage_id' => $storage->id],
                ['disk' => 10 * $gib],
            ))
            ->assertCreated();
    });

    it('passes over a bridge kept out of placement unless it is named', function (): void {
        $node = Node::factory()->create(['tags' => ['fra']]);
        $node->storages()->attach(Storage::factory()->create());
        $nat = NetworkInterface::factory()->for($node)->create(['name' => 'natnet', 'is_placement_target' => false]);
        $public = NetworkInterface::factory()->for($node)->create(['name' => 'vmbr0']);

        $this->withToken($this->token)
            ->postJson('/api/application/v1/servers', provisioningPayload(['node_tags' => ['fra']]))
            ->assertCreated();

        expect(Server::query()->latest('id')->value('network_interface_id'))->toBe($public->id);

        $this->withToken($this->token)
            ->postJson('/api/application/v1/servers', provisioningPayload(
                ['node_id' => $node->id],
                ['network_interface_id' => $nat->id],
            ))
            ->assertCreated();

        expect(Server::query()->latest('id')->value('network_interface_id'))->toBe($nat->id);
    });

    it('places on a full storage only when no other has room, and never on one kept out of placement', function (): void {
        $gib = 1024 * 1024 * 1024;
        $node = Node::factory()->create(['tags' => ['fra']]);
        $full = Storage::factory()->create(['size' => 10 * $gib, 'overallocate' => 0]);
        $manual = Storage::factory()->create(['is_placement_target' => false]);
        $open = Storage::factory()->create();
        $node->storages()->attach([$full->id, $manual->id, $open->id]);
        NetworkInterface::factory()->for($node)->create();

        $this->withToken($this->token)
            ->postJson('/api/application/v1/servers', provisioningPayload(['node_tags' => ['fra']], ['disk' => 20 * $gib]))
            ->assertCreated();

        expect(Server::query()->latest('id')->value('storage_id'))->toBe($open->id);

        $open->update(['is_placement_target' => false]);

        $this->withToken($this->token)
            ->postJson('/api/application/v1/servers', provisioningPayload(['node_tags' => ['fra']], ['disk' => 20 * $gib]))
            ->assertJsonValidationErrorFor('node_tags');

        // Picked by hand, a storage kept out of placement still takes the server.
        $this->withToken($this->token)
            ->postJson('/api/application/v1/servers', provisioningPayload(
                ['node_id' => $node->id, 'storage_id' => $manual->id],
                ['disk' => 20 * $gib],
            ))
            ->assertCreated();
    });

    it('leaves the storage backups go to for last', function (): void {
        $node = Node::factory()->create(['tags' => ['fra']]);
        // A network share: plenty of room, which is what used to win.
        $share = Storage::factory()->create(['size' => 9000 * 1024 ** 3, 'pve_content' => 'images,backup']);
        $local = Storage::factory()->create(['size' => 100 * 1024 ** 3, 'pve_content' => 'images']);
        $node->storages()->attach([$share->id, $local->id]);
        NetworkInterface::factory()->for($node)->create();

        $place = fn () => $this->withToken($this->token)
            ->postJson('/api/application/v1/servers', provisioningPayload(['node_tags' => ['fra']]))
            ->assertCreated();

        $place();
        expect(Server::query()->latest('id')->value('storage_id'))->toBe($local->id);

        $local->update(['is_placement_target' => false]);
        $place();
        expect(Server::query()->latest('id')->value('storage_id'))->toBe($share->id);
    });
});

it('installs ssh keys with the build and lets them stand in for a password', function (): void {
    $node = nodeWithParts();
    $image = installableImage();
    $key = EC::createKey('Ed25519')->getPublicKey()->toString('OpenSSH');

    $this->withToken($this->token)
        ->postJson('/api/application/v1/servers', provisioningPayload([
            'node_id' => $node->id,
            'vmid' => 12345,
            'deferred_os_selection' => false,
            'image_uuid' => $image->uuid,
            'ssh_keys' => [$key],
        ]))
        ->assertCreated();

    $deployment = Server::query()->latest('id')->first()->deployments()->sole();
    expect($deployment->steps()->pluck('name')->all())
        ->toContain('update-ssh-keys')
        ->not->toContain('update-password');
});

it('builds the virtual machine whatever the retired should_create_vm says', function (): void {
    $node = nodeWithParts();
    $image = installableImage();

    $this->withToken($this->token)
        ->postJson('/api/application/v1/servers', provisioningPayload([
            'node_id' => $node->id,
            'vmid' => 12345,
            'deferred_os_selection' => false,
            'should_create_vm' => false,
            'image_uuid' => $image->uuid,
            'account_password' => 'Correct-Horse-9',
        ]))
        ->assertCreated();

    $deployment = Server::query()->latest('id')->first()->deployments()->sole();
    expect($deployment->type)->toBe(DeploymentType::INSTALL)
        ->and($deployment->steps()->orderBy('sequence')->pluck('name')->take(3)->all())
        ->toBe(['fetch-image', 'import', 'configure']);
});

it('needs an image unless the owner picks the OS', function (): void {
    $node = nodeWithParts();

    // `should_create_vm: false` used to make this a server with no VM, which
    // was never built and ended in Install failed.
    $this->withToken($this->token)
        ->postJson('/api/application/v1/servers', provisioningPayload([
            'node_id' => $node->id,
            'deferred_os_selection' => false,
            'should_create_vm' => false,
            'account_password' => 'Correct-Horse-9',
        ]))
        ->assertJsonValidationErrorFor('image_uuid');

    expect(Server::query()->count())->toBe(0);
});

it('keeps the image a server was built from on the server', function (): void {
    $node = nodeWithParts();
    $image = installableImage();

    $this->withToken($this->token)
        ->postJson('/api/application/v1/servers', provisioningPayload([
            'node_id' => $node->id,
            'vmid' => 12345,
            'deferred_os_selection' => false,
            'image_uuid' => $image->uuid,
            'account_password' => 'Correct-Horse-9',
        ]))
        ->assertCreated();

    $server = Server::query()->latest('id')->first();

    // On the server itself, so it outlives the pruned deployment history.
    expect($server->image_definition_id)->toBe($image->id)
        ->and($server->image_version_id)->toBe($image->latestVersion()->id);
});

it('rejects something that is not an ssh key', function (): void {
    $node = nodeWithParts();

    $this->withToken($this->token)
        ->postJson('/api/application/v1/servers', provisioningPayload([
            'node_id' => $node->id,
            'ssh_keys' => ['not a key'],
        ]))
        ->assertJsonValidationErrorFor('ssh_keys.0');
});

it('refuses a hostname Proxmox would refuse', function (string $hostname): void {
    $this->withToken($this->token)
        ->postJson('/api/application/v1/servers', provisioningPayload(['node_id' => nodeWithParts()->id, 'hostname' => $hostname]))
        ->assertJsonValidationErrors('hostname');

    expect(Server::query()->count())->toBe(0);
})->with(['web_1', '-web', 'web 1']);
