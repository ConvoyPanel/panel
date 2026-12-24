<?php

use App\Enums\Server\ServerPermission;
use App\Models\ImageUpload;
use App\Models\ServerPreset;
use App\Models\User;
use App\Services\Api\CreateApplicationTokenService;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage as Filesystem;

/*
 * A value of the wrong type is the caller's mistake: it gets a 422 naming the field, never the 500
 * that Postgres or a typed argument answers with.
 */

beforeEach(function () {
    Http::fake(['*' => Http::response(['data' => []])]);
    [$this->owner, $this->node, $this->server] = createServerModel();
    $this->token = app(CreateApplicationTokenService::class)->handle(null, 'fuzz')->plainTextToken;
});

function wrongTypes(): array
{
    return ['abc', '1.5', '1e3', 1.5, 1e30, '99999999999999999999', "a\0b", ['a'], ['a' => 1]];
}

it('refuses a wrong type when creating a server', function (string $field) {
    foreach (wrongTypes() as $value) {
        $body = [
            'name' => 'Web', 'hostname' => 'web-1', 'user_id' => $this->owner->id,
            'node_id' => $this->node->id, 'storage_id' => $this->server->storage_id,
            'deferred_os_selection' => false, 'should_start_on_completion' => false, 'account_password' => 'Secret123!',
            'limits' => [
                'cpu' => 1, 'memory' => 1024 ** 3, 'disk' => 1024 ** 3, 'bandwidth' => -1,
                'network_interface_id' => $this->server->network_interface_id, 'vlan_tag' => 12,
                'backups' => ['count' => -1, 'size' => -1],
            ],
        ];
        Arr::set($body, $field, $value);

        $this->withToken($this->token)->postJson('/api/application/servers', $body)->assertUnprocessable();
    }
})->with([
    'node_id', 'user_id', 'storage_id', 'image_uuid', 'server_preset_uuid', 'vmid', 'limits', 'limits.cpu', 'limits.memory',
    'limits.disk', 'limits.network_interface_id', 'limits.disks', 'limits.disks.0.storage_id', 'limits.addresses.0',
]);

it('refuses a wrong type in a server preset', function (string $field) {
    foreach (wrongTypes() as $value) {
        $body = ['name' => 'Small', 'settings' => ['node_id' => $this->node->id]];
        Arr::set($body, $field, $value);

        $this->withToken($this->token)->postJson('/api/application/server-presets', $body)->assertUnprocessable();
    }

    expect(ServerPreset::query()->count())->toBe(0);
})->with([
    'settings.node_id', 'settings.storage_id', 'settings.image_uuid', 'settings.image_group_uuid',
    'settings.network_interface_id', 'settings.disks.0.storage_id',
]);

it('refuses a wrong type when changing a server', function () {
    $build = [
        'cpu' => $this->server->cpu, 'memory' => $this->server->memory, 'disk' => $this->server->disk,
        'bandwidth_limit' => -1, 'backup_count_limit' => -1, 'backup_size_limit' => -1,
    ];
    $this->withToken($this->token);

    foreach (['cpu', 'memory', 'disk', 'network_interface_id', 'address_ids.0'] as $field) {
        foreach (wrongTypes() as $value) {
            $body = $build;
            Arr::set($body, $field, $value);
            $this->patchJson("/api/application/servers/{$this->server->id}/settings/build", $body)
                ->assertJsonValidationErrorFor($field);
        }
    }

    $this->patchJson("/api/application/servers/{$this->server->id}/settings/build", [...$build, 'cpu' => 2 ** 40])
        ->assertJsonValidationErrorFor('cpu');

    foreach (wrongTypes() as $value) {
        $this->patchJson("/api/application/servers/{$this->server->id}", ['user_id' => $value])
            ->assertJsonValidationErrorFor('user_id');
    }
});

it('refuses a wrong type when looking up an address', function () {
    $this->withToken($this->token);
    $url = "/api/application/nodes/{$this->node->id}/addresses/resolve";

    $this->postJson($url, ['ip' => '10.0.0.1', 'network_interface_id' => 'abc'])
        ->assertJsonValidationErrorFor('network_interface_id');
    $this->postJson($url, ['ip' => "10.0.0.1\0b"])->assertUnprocessable();
});

it('refuses a wrong type on a server\'s own pages', function () {
    $url = "/api/client/servers/{$this->server->uuid}";
    $this->actingAs($this->owner)->withSession(confirmedSession());

    foreach (['ide9', ',legacy=c', 'scsi31', "scsi0\n;", ['scsi0']] as $device) {
        $this->putJson("{$url}/settings/hardware/boot-order", ['order' => [$device]])
            ->assertJsonValidationErrorFor('order.0');
    }
    $this->putJson("{$url}/settings/hardware/boot-order", ['order' => array_fill(0, 2000, 'scsi0')])
        ->assertJsonValidationErrorFor('order');

    foreach (['image_uuid', 'image_version_uuid'] as $field) {
        $this->postJson("{$url}/settings/reinstall", [$field => 'not-a-uuid'])->assertJsonValidationErrorFor($field);
    }

    $this->putJson("{$url}/settings/auth", ['type' => 'password', 'password' => ['Secret123!']])
        ->assertJsonValidationErrorFor('password');

    $rule = ['direction' => 'in', 'action' => 'ACCEPT', 'enabled' => true];
    $this->postJson("{$url}/firewall/rules", [...$rule, 'protocol' => ['tcp']])->assertJsonValidationErrorFor('protocol');
    $this->postJson("{$url}/firewall/rules", [...$rule, 'comment' => "a\nb"])->assertJsonValidationErrorFor('comment');

    $this->postJson("{$url}/power", ['command' => ['start']])->assertUnprocessable();
    $this->actingAs(subuser($this->server, [ServerPermission::POWER_START], User::factory()->create()))
        ->postJson("{$url}/power", ['command' => ['start']])
        ->assertForbidden();
});

it('puts what Proxmox refuses in a firewall rule on its field', function () {
    Http::swap(new Factory);
    Http::fake(fn ($request) => $request->method() === 'POST'
        ? Http::response(['data' => null, 'errors' => ['source' => "no such alias 'myalias'\n", 'dport' => "invalid port 'no-service'"]], 400)
        : Http::response(['data' => []]));

    $this->actingAs($this->owner)
        ->postJson("/api/client/servers/{$this->server->uuid}/firewall/rules", [
            'direction' => 'in', 'action' => 'ACCEPT', 'enabled' => true, 'protocol' => 'tcp',
            'source_address' => 'dc/myalias', 'destination_port' => 'no-service',
        ])
        ->assertJsonValidationErrors([
            'source_address' => "Proxmox didn't accept this value: no such alias 'myalias'.",
            'destination_port' => "Proxmox didn't accept this value: invalid port 'no-service'.",
        ]);
});

it('refuses a wrong type on the account pages', function () {
    $this->actingAs($this->owner)->withSession(confirmedSession());

    $this->postJson('/api/client/account/api-keys', ['name' => 'x', 'expires_at' => 1e20])
        ->assertJsonValidationErrorFor('expires_at');
    $this->postJson('/api/client/account/passkeys/verify-registration', [])->assertBadRequest();
});

it('opens an image upload for an application token', function () {
    Filesystem::fake('local');

    $this->withToken($this->token)
        ->postJson('/api/application/images/uploads', ['file_name' => 'a.qcow2', 'size' => 10])
        ->assertCreated();

    expect(ImageUpload::query()->sole()->user_id)->toBeNull();
});

it('keeps a page to at least one item and at most the list\'s limit', function (string $perPage, int $expected) {
    $this->withToken($this->token)
        ->getJson("/api/application/users?per_page={$perPage}")
        ->assertOk()
        ->assertJsonPath('pagination.perPage', $expected);
})->with([['-1', 1], ['0', 1], ['1000', 100], ['', 50], ['7', 7]]);
