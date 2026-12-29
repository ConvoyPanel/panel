<?php

use App\Models\NetworkInterface;
use App\Models\ServerPreset;
use App\Services\Api\CreateApplicationTokenService;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * A plan has the same names and units wherever it goes: creating a server, changing one, a preset,
 * and the answers.
 */
beforeEach(function (): void {
    Bus::fake();
    [, $this->node, $this->server] = createServerModel();
    $this->bridge = NetworkInterface::factory()->for($this->node)->create();
    $this->node->update(['cpu_count' => 64, 'memory' => 256 * 1024 ** 3]);
    fakeProxmox([
        '*/cluster/nextid*' => Http::response(['data' => 4321]),
        '*/cluster/resources*' => Http::response(['data' => []]),
        '*/nodes/*/storage' => Http::response(['data' => []]),
        '*/firewall/ipset' => Http::response(['data' => []]),
    ]);

    $this->withToken(app(CreateApplicationTokenService::class)->handle(null, 'billing')->plainTextToken);
    $this->plan = [
        'cpu' => 4,
        'memory' => 8 * 1024 ** 3,
        'disk' => $this->server->disk + 1024 ** 3,
        'bandwidth' => 20 * 1000 ** 4,
        'speed_limit' => null,
        'backups' => ['count' => 3, 'size' => -1],
    ];
    $this->preset = fn (array $settings = []) => $this->postJson('/api/application/v1/server-presets', [
        'name' => fake()->unique()->word(), 'settings' => ['limits' => $this->plan, ...$settings],
    ])->assertCreated();
});

it('takes one plan for a new server, a change and a preset, and answers with it', function (): void {
    $created = $this->postJson('/api/application/v1/servers', [
        'name' => 'Web', 'hostname' => 'web-1', 'user_id' => $this->server->user_id, 'deferred_os_selection' => true, 'should_start_on_completion' => false,
        'node_id' => $this->node->id, 'storage_id' => $this->server->storage_id,
        'limits' => [...$this->plan, 'network_interface_id' => $this->bridge->id, 'vlan_tag' => null],
    ])->assertCreated()->json('data.limits');

    $changed = $this->patchJson("/api/application/v1/servers/{$this->server->uuid}/settings/build", ['limits' => $this->plan])
        ->assertOk()->json('data.limits');

    $saved = ($this->preset)()->json('data.settings.limits');

    foreach ([$created, $changed, $saved] as $limits) {
        expect(Arr::only($limits, ['cpu', 'memory', 'disk', 'bandwidth', 'backups']))->toEqual(Arr::except($this->plan, 'speed_limit'))
            ->and($limits)->toHaveKey('speed_limit', null);
    }
});

it('changes a plan by its preset', function (): void {
    $this->server->update(['speed_limit' => 5_000_000, 'vlan_tag' => null]);
    $uuid = ($this->preset)(['node_tags' => ['elsewhere'], 'tags' => ['nomail'], 'should_start_on_completion' => true])->json('data.uuid');

    $this->patchJson("/api/application/v1/servers/{$this->server->uuid}/settings/build", [
        'server_preset_uuid' => $uuid, 'limits' => ['cpu' => 6],
    ])->assertOk();

    expect($this->server->fresh())
        ->cpu->toBe(6) // the request wins
        ->memory->toBe($this->plan['memory'])
        ->disk->toBe($this->plan['disk'])
        ->bandwidth_limit->toBe($this->plan['bandwidth'])
        ->speed_limit->toBeNull()
        ->backup_count_limit->toBe(3)
        ->backup_size_limit->toBe(-1)
        // Where it is and what's on it stay.
        ->node_id->toBe($this->node->id)
        ->tags->toBe($this->server->tags);
});

it('leaves what the preset does not say', function (): void {
    $this->server->update(['speed_limit' => 5_000_000, 'backup_count_limit' => 7]);
    $preset = ServerPreset::factory()->create(['settings' => ['limits' => ['cpu' => 2]]]);

    $this->patchJson("/api/application/v1/servers/{$this->server->uuid}/settings/build", ['server_preset_uuid' => $preset->uuid])->assertOk();

    expect($this->server->fresh())->cpu->toBe(2)->speed_limit->toBe(5_000_000)->backup_count_limit->toBe(7)->memory->toBe($this->server->memory);
});

it('says when the disk of a smaller plan would shrink', function (): void {
    $this->server->update(['disk' => 100 * 1024 ** 3]);
    $preset = ServerPreset::factory()->create();
    $change = fn (array $body) => $this->patchJson("/api/application/v1/servers/{$this->server->uuid}/settings/build", ['server_preset_uuid' => $preset->uuid, ...$body]);

    $change([])->assertJsonValidationErrorFor('limits.disk');
    $change(['limits' => ['disk' => 100 * 1024 ** 3]])->assertOk();

    expect($this->server->fresh()->cpu)->toBe(2);
});

it('refuses a preset that is not there and the names from before', function (): void {
    $url = "/api/application/v1/servers/{$this->server->uuid}/settings/build";

    $this->patchJson($url, ['server_preset_uuid' => fake()->uuid()])->assertJsonValidationErrorFor('server_preset_uuid');

    foreach (['cpu', 'bandwidth_limit', 'backup_count_limit', 'address_ids', 'vlan_tag'] as $name) {
        $this->patchJson($url, [$name => 1])->assertJsonPath('code', 'unknown_parameter')->assertJsonValidationErrorFor($name);
    }

    $this->postJson('/api/application/v1/server-presets', ['name' => 'Old', 'settings' => ['memory' => 2048]])
        ->assertJsonPath('code', 'unknown_parameter');
});

it('saves a preset unchanged when what was read is sent back', function (): void {
    $answer = ($this->preset)(['node_tags' => []]);
    $settings = ServerPreset::query()->sole()->settings;
    $snake = function (array $values) use (&$snake) {
        return collect($values)->mapWithKeys(fn ($value, $key) => [
            is_string($key) ? Str::snake($key) : $key => is_array($value) ? $snake($value) : $value,
        ])->all();
    };

    $this->putJson('/api/application/v1/server-presets/'.$answer->json('data.uuid'), [
        'name' => $answer->json('data.name'), 'settings' => $snake($answer->json('data.settings')),
    ])->assertOk();

    expect(ServerPreset::query()->sole()->settings)->toEqual($settings);
});
