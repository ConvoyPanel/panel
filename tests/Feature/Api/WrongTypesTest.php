<?php

use App\Enums\Server\ServerPermission;
use App\Models\ImageUpload;
use App\Models\ServerPreset;
use App\Models\User;
use App\Services\Api\CreateAccountTokenService;
use App\Services\Api\CreateApplicationTokenService;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage as Filesystem;

/*
 * A value of the wrong type is the caller's mistake: it gets a 422 naming the field, never the 500
 * that Postgres or a typed argument answers with.
 */

beforeEach(function (): void {
    Http::fake(['*' => Http::response(['data' => []])]);
    [$this->owner, $this->node, $this->server] = createServerModel();
    $this->token = app(CreateApplicationTokenService::class)->handle(null, 'fuzz')->plainTextToken;
});

function wrongTypes(): array
{
    return ['abc', '1.5', '1e3', 1.5, 1e30, '99999999999999999999', "a\0b", ['a'], ['a' => 1]];
}

it('refuses a wrong type when creating a server', function (string $field): void {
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

        $this->withToken($this->token)->postJson('/api/application/v1/servers', $body)->assertUnprocessable();
    }
})->with([
    'node_id', 'user_id', 'storage_id', 'image_uuid', 'server_preset_uuid', 'vmid', 'limits', 'limits.cpu', 'limits.memory',
    'limits.disk', 'limits.network_interface_id', 'limits.disks', 'limits.disks.0.storage_id', 'limits.addresses.0',
]);

it('refuses a wrong type in a server preset', function (string $field): void {
    foreach (wrongTypes() as $value) {
        $body = ['name' => 'Small', 'settings' => ['node_id' => $this->node->id]];
        Arr::set($body, $field, $value);

        $this->withToken($this->token)->postJson('/api/application/v1/server-presets', $body)->assertUnprocessable();
    }

    expect(ServerPreset::query()->count())->toBe(0);
})->with([
    'settings.node_id', 'settings.storage_id', 'settings.image_uuid', 'settings.image_group_uuid',
    'settings.limits', 'settings.limits.cpu', 'settings.limits.memory', 'settings.limits.speed_limit',
    'settings.limits.network_interface_id', 'settings.limits.disks.0.storage_id', 'settings.limits.disks.0.size',
]);

it('refuses a wrong type when changing a server', function (): void {
    $build = buildBody($this->server);
    $this->withToken($this->token);

    foreach (['limits.cpu', 'limits.memory', 'limits.disk', 'limits.network_interface_id', 'limits.addresses.0', 'server_preset_uuid'] as $field) {
        foreach (wrongTypes() as $value) {
            $body = $build;
            Arr::set($body, $field, $value);
            $this->patchJson("/api/application/v1/servers/{$this->server->id}/settings/build", $body)
                ->assertJsonValidationErrorFor($field);
        }
    }

    foreach (['limits', 'limits.backups'] as $field) {
        foreach (wrongTypes() as $value) {
            $this->patchJson("/api/application/v1/servers/{$this->server->id}/settings/build", buildBody($this->server, [$field => $value]))
                ->assertUnprocessable();
        }
    }

    $this->patchJson("/api/application/v1/servers/{$this->server->id}/settings/build", buildBody($this->server, ['limits.cpu' => 2 ** 40]))
        ->assertJsonValidationErrorFor('limits.cpu');

    foreach (wrongTypes() as $value) {
        $this->patchJson("/api/application/v1/servers/{$this->server->id}", ['user_id' => $value])
            ->assertJsonValidationErrorFor('user_id');
    }
});

it('refuses a wrong type when looking up an address', function (): void {
    $this->withToken($this->token);
    $url = "/api/application/v1/nodes/{$this->node->id}/addresses/resolve";

    $this->postJson($url, ['ip' => '10.0.0.1', 'network_interface_id' => 'abc'])
        ->assertJsonValidationErrorFor('network_interface_id');
    $this->postJson($url, ['ip' => "10.0.0.1\0b"])->assertUnprocessable();
});

it('refuses a wrong type on a server\'s own pages', function (): void {
    $url = "/api/client/v1/servers/{$this->server->uuid}";
    $this->actingAs($this->owner)->withSession(confirmedSession());

    foreach (['ide9', ',legacy=c', 'scsi31', "scsi0\n;", ['scsi0']] as $device) {
        $this->putJson("{$url}/settings/hardware/boot-order", ['boot_order' => [$device]])
            ->assertJsonValidationErrorFor('boot_order.0');
    }
    $this->putJson("{$url}/settings/hardware/boot-order", ['boot_order' => array_fill(0, 2000, 'scsi0')])
        ->assertJsonValidationErrorFor('boot_order');

    foreach (['image_uuid', 'image_version_uuid'] as $field) {
        $this->postJson("{$url}/settings/reinstall", [$field => 'not-a-uuid'])->assertJsonValidationErrorFor($field);
    }

    $this->putJson("{$url}/settings/auth", ['type' => 'password', 'password' => ['Secret123!']])
        ->assertJsonValidationErrorFor('password');

    $rule = ['direction' => 'in', 'action' => 'ACCEPT', 'is_enabled' => true];
    $this->postJson("{$url}/firewall/rules", [...$rule, 'protocol' => ['tcp']])->assertJsonValidationErrorFor('protocol');
    $this->postJson("{$url}/firewall/rules", [...$rule, 'comment' => "a\nb"])->assertJsonValidationErrorFor('comment');

    $this->postJson("{$url}/power", ['command' => ['start']])->assertUnprocessable();
    $this->actingAs(subuser($this->server, [ServerPermission::POWER_START], User::factory()->create()))
        ->postJson("{$url}/power", ['command' => ['start']])
        ->assertForbidden();
});

it('puts what Proxmox refuses in a firewall rule on its field', function (): void {
    Http::swap(new Factory);
    Http::fake(fn ($request) => $request->method() === 'POST'
        ? Http::response(['data' => null, 'errors' => ['source' => "no such alias 'myalias'\n", 'dport' => "invalid port 'no-service'"]], 400)
        : Http::response(['data' => []]));

    $this->actingAs($this->owner)
        ->postJson("/api/client/v1/servers/{$this->server->uuid}/firewall/rules", [
            'direction' => 'in', 'action' => 'ACCEPT', 'is_enabled' => true, 'protocol' => 'tcp',
            'source_address' => 'dc/myalias', 'destination_port' => 'no-service',
        ])
        ->assertJsonValidationErrors([
            'source_address' => "Proxmox didn't accept this value: no such alias 'myalias'.",
            'destination_port' => "Proxmox didn't accept this value: invalid port 'no-service'.",
        ]);
});

it('refuses a wrong type on the account pages', function (): void {
    $this->actingAs($this->owner)->withSession(confirmedSession());

    $this->postJson('/api/client/v1/account/api-keys', ['name' => 'x', 'expires_at' => 1e20])
        ->assertJsonValidationErrorFor('expires_at');
    $this->postJson('/api/client/v1/account/passkeys/verify-registration', [])->assertConflict();
});

it('opens an image upload for an application token', function (): void {
    Filesystem::fake('local');

    $this->withToken($this->token)
        ->postJson('/api/application/v1/images/uploads', ['file_name' => 'a.qcow2', 'size' => 10])
        ->assertCreated();

    expect(ImageUpload::query()->sole()->user_id)->toBeNull();
});

it('keeps a page to at least one item and at most the list\'s limit', function (string $perPage, int $expected): void {
    $this->withToken($this->token)
        ->getJson("/api/application/v1/users?per_page={$perPage}")
        ->assertOk()
        ->assertJsonPath('pagination.per_page', $expected);
})->with([['-1', 1], ['0', 1], ['1000', 100], ['', 50], ['7', 7]]);

it('gives a server\'s backups and activity as many a page as any other list', function (string $list): void {
    [$owner, , $server] = createServerModel();

    $this->withToken(app(CreateAccountTokenService::class)->handle($owner, 'mine')->plainTextToken)
        ->getJson("/api/client/v1/servers/{$server->uuid}/{$list}")
        ->assertOk()
        ->assertJsonPath('pagination.per_page', 50);
})->with(['backups', 'audit-logs']);
