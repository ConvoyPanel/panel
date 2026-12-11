<?php

use Convoy\Casts\MebibytesToAndFromBytes;
use Convoy\Enums\Api\ApiKeyType;
use Convoy\Models\Location;
use Convoy\Models\Node;
use Convoy\Models\Server;
use Convoy\Models\User;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;

// A limit left blank means no limit and is stored as null. A limit of 0 is a
// quota of nothing: the rate-limit sync throttles the server as soon as it
// runs. Every way in has to keep the two apart (#267).

const BW_MISSING = '__missing__';

const BW_FIELDS = [
    'bandwidth' => ['create' => 'limits.bandwidth', 'build' => 'bandwidth_limit'],
    'snapshots' => ['create' => 'limits.snapshots', 'build' => 'snapshot_limit'],
    'backups' => ['create' => 'limits.backups', 'build' => 'backup_limit'],
];

beforeEach(function () {
    // The build sync after an update calls the node, which catches a Proxmox
    // error and carries on.
    Http::fake(['*' => Http::response(['data' => null, 'message' => 'offline'], 500)]);

    $this->admin = User::factory()->create(['root_admin' => true]);
    $this->owner = User::factory()->create();
    $this->node = Node::factory()->for(Location::factory())->create();
});

/**
 * Sends one limit through a write path and returns the response and the server
 * it left behind (null when none was created).
 *
 * @return array{TestResponse, ?Server}
 */
function bwWrite(string $path, string $field, mixed $value): array
{
    [$api, $action] = explode(' ', $path);
    $test = test();
    $prefix = $api === 'application' ? '/api/application' : '/api/admin';
    $request = $api === 'application'
        ? $test->withToken($test->admin->createToken('bw', ApiKeyType::APPLICATION)->plainTextToken)
        : $test->actingAs($test->admin);

    if ($action === 'create') {
        $payload = [
            'name' => 'bw',
            'user_id' => $test->owner->id,
            'node_id' => $test->node->id,
            'vmid' => 4242,
            'hostname' => 'bw.example.com',
            'limits' => [
                'cpu' => 1,
                'memory' => 1024 * 1048576,
                'disk' => 10 * 1024 * 1048576,
                'snapshots' => null,
                'backups' => null,
                'bandwidth' => null,
                'address_ids' => [],
            ],
            'should_create_server' => false,
            'start_on_completion' => false,
        ];
        $value === BW_MISSING
            ? Arr::forget($payload, BW_FIELDS[$field]['create'])
            : Arr::set($payload, BW_FIELDS[$field]['create'], $value);

        $response = $request->postJson("{$prefix}/servers", $payload);

        return [$response, $response->status() === 500 ? null : Server::firstWhere('vmid', 4242)];
    }

    $server = Server::factory()->for($test->node)->for($test->owner)->create();
    $payload = [
        'cpu' => 2,
        'memory' => 2048 * 1048576,
        'disk' => 20 * 1024 * 1048576,
        'address_ids' => [],
        'snapshot_limit' => 16,
        'backup_limit' => 16,
        'bandwidth_limit' => 100 * 1024 * 1048576,
        'bandwidth_usage' => 0,
    ];
    $value === BW_MISSING
        ? Arr::forget($payload, BW_FIELDS[$field]['build'])
        : Arr::set($payload, BW_FIELDS[$field]['build'], $value);

    $response = $request->patchJson("{$prefix}/servers/{$server->uuid}/settings/build", $payload);

    return [$response, $response->status() === 500 ? null : $server->fresh()];
}

function bwStored(?Server $server, string $field): mixed
{
    return $server?->getRawOriginal(BW_FIELDS[$field]['build']);
}

/**
 * What the server's owner is told the limit is.
 */
function bwClientLimit(Server $server, string $field): mixed
{
    app('auth')->forgetGuards();

    return test()->flushHeaders()->actingAs(test()->owner)
        ->getJson("/api/client/servers/{$server->uuid}")
        ->assertOk()
        ->json("data.limits.{$field}");
}

dataset('write paths', ['admin create', 'admin build', 'application create', 'application build']);
dataset('limits', array_keys(BW_FIELDS));

dataset('no limit', [
    'null' => [null],
    'an empty string' => [''],
    'spaces' => ['   '],
]);

dataset('a limit of 0', [
    '0' => [0],
    '"0"' => ['0'],
    '0.0' => [0.0],
]);

dataset('refused', [
    'a missing key' => [BW_MISSING],
    '-1' => [-1],
    '0.5' => [0.5],
    '"abc"' => ['abc'],
    'false' => [false],
]);

it('stores a blank limit as no limit', function (string $path, string $field, mixed $value) {
    [$response, $server] = bwWrite($path, $field, $value);

    $response->assertOk()->assertJsonPath("data.limits.{$field}", null);
    expect(bwStored($server, $field))->toBeNull()
        ->and(bwClientLimit($server, $field))->toBeNull();
})->with('write paths')->with('limits')->with('no limit');

it('stores a limit of 0 as 0', function (string $path, string $field, mixed $value) {
    [$response, $server] = bwWrite($path, $field, $value);

    $response->assertOk()->assertJsonPath("data.limits.{$field}", 0);
    expect(bwStored($server, $field))->toBe(0)
        ->and(bwClientLimit($server, $field))->toBe(0);
})->with('write paths')->with('limits')->with('a limit of 0');

it('refuses a limit that is not a whole number of at least 0', function (string $path, string $field, mixed $value) {
    [$response, $server] = bwWrite($path, $field, $value);

    $response->assertUnprocessable();

    if (str_ends_with($path, 'create')) {
        expect($server)->toBeNull();
    } else {
        // Left as it was.
        expect(bwStored($server, $field))->toBe($field === 'bandwidth' ? 102400 : 16);
    }
})->with('write paths')->with('limits')->with('refused');

it('stores a bandwidth limit in whole MiB', function (string $path, int $bytes, int $mebibytes) {
    [$response, $server] = bwWrite($path, 'bandwidth', $bytes);

    $response->assertOk();
    expect(bwStored($server, 'bandwidth'))->toBe($mebibytes)
        ->and(bwClientLimit($server, 'bandwidth'))->toBe($bytes);
})->with('write paths')->with([
    '1 MiB' => [1048576, 1],
    'the largest' => [MebibytesToAndFromBytes::MAX_BYTES, 2147483647],
]);

it('refuses a bandwidth limit past the largest', function (string $path) {
    bwWrite($path, 'bandwidth', MebibytesToAndFromBytes::MAX_BYTES + 1)[0]
        ->assertUnprocessable()
        ->assertJsonValidationErrors([str_ends_with($path, 'create') ? 'limits.bandwidth' : 'bandwidth_limit']);
})->with('write paths');
