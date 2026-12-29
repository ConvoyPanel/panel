<?php

use App\Enums\Audit\AuditEvent;
use App\Models\AuditLog;
use App\Models\NetworkInterface;
use App\Models\Node;
// Storage is attached to nodes through a pivot, so a storage needs no node to
// exist — which is exactly the case this file's node-scoping test covers.
use App\Models\ServerPreset;
use App\Models\Storage;
use App\Models\User;

beforeEach(function (): void {
    $this->admin = User::factory()->create(['is_root_admin' => true]);
});

it('can fetch presets', function (): void {
    ServerPreset::factory()->count(2)->create();

    $response = $this->actingAs($this->admin)->getJson('/api/admin/server-presets');

    $response->assertOk()->assertJsonCount(2, 'data');
});

it('can create a preset', function (): void {
    $response = $this->actingAs($this->admin)->postJson('/api/admin/server-presets', [
        'name' => 'Small NVMe',
        'description' => 'The usual small build.',
        'settings' => ['limits' => [
            'cpu' => 2,
            'memory' => 2 * 1024 ** 3,
            'disk' => 20 * 1024 ** 3,
        ]],
    ]);

    $response->assertCreated()
        ->assertJsonPath('data.name', 'Small NVMe')
        ->assertJsonPath('data.settings.limits.cpu', 2);

    expect(ServerPreset::query()->where('name', 'Small NVMe')->exists())->toBeTrue();
});

it('drops settings left blank rather than storing them as null', function (): void {
    $this->actingAs($this->admin)->postJson('/api/admin/server-presets', [
        'name' => 'Just the CPU',
        'settings' => [
            'node_id' => null,
            'limits' => ['cpu' => 4, 'memory' => null, 'disks' => [], 'backups' => ['count' => null]],
        ],
    ])->assertCreated();

    expect(ServerPreset::query()->where('name', 'Just the CPU')->sole()->settings)
        ->toBe(['limits' => ['cpu' => 4]]);
});

it('ignores the retired create-the-VM-now setting', function (): void {
    $this->actingAs($this->admin)->postJson('/api/admin/server-presets', [
        'name' => 'Old client',
        'settings' => ['limits' => ['cpu' => 2], 'should_create_vm' => false],
    ])
        ->assertCreated()
        ->assertJsonMissingPath('data.settings.should_create_vm');

    expect(ServerPreset::query()->where('name', 'Old client')->sole()->settings)
        ->toBe(['limits' => ['cpu' => 2]]);
});

it('saves that nothing is limited, which leaving a limit out does not say', function (): void {
    $this->actingAs($this->admin)->postJson('/api/admin/server-presets', [
        'name' => 'No ceilings',
        'settings' => ['limits' => ['bandwidth' => -1, 'speed_limit' => null]],
    ])->assertCreated()->assertJsonPath('data.settings.limits.speed_limit', null);

    expect(ServerPreset::query()->where('name', 'No ceilings')->sole()->settings)
        ->toEqual(['limits' => ['bandwidth' => -1, 'speed_limit' => null]]);

    ServerPreset::factory()->create(['settings' => ['limits' => ['cpu' => 1]]]);

    expect($this->getJson('/api/admin/server-presets')->json('data.*.settings.limits'))
        ->{0}->toHaveKey('speed_limit')
        ->{1}->not->toHaveKey('speed_limit');
});

it('refuses a speed limit under 1 MB/s', function (): void {
    $this->actingAs($this->admin)->postJson('/api/admin/server-presets', [
        'name' => 'A stopped NIC',
        'settings' => ['limits' => ['speed_limit' => 999_999]],
    ])->assertStatus(422)->assertJsonValidationErrors('settings.limits.speed_limit');
});

it('refuses a node-scoped setting saved without its node', function (): void {
    $storage = Storage::factory()->create();

    $response = $this->actingAs($this->admin)->postJson('/api/admin/server-presets', [
        'name' => 'Storage without a node',
        'settings' => [
            'storage_id' => $storage->id,
        ],
    ]);

    $response->assertStatus(422)->assertJsonValidationErrors('settings.node_id');
});

it('refuses an interface that belongs to another node', function (): void {
    $node = Node::factory()->create();
    $otherNode = Node::factory()->create();
    $interface = NetworkInterface::factory()->create(['node_id' => $otherNode->id]);

    $response = $this->actingAs($this->admin)->postJson('/api/admin/server-presets', [
        'name' => 'Wrong bridge',
        'settings' => [
            'node_id' => $node->id,
            'limits' => ['network_interface_id' => $interface->id],
        ],
    ]);

    $response->assertStatus(422)
        ->assertJsonValidationErrors('settings.limits.network_interface_id');
});

it('can update a preset', function (): void {
    $preset = ServerPreset::factory()->create();

    $response = $this->actingAs($this->admin)->putJson("/api/admin/server-presets/{$preset->uuid}", [
        'name' => 'Renamed',
        'description' => null,
        'settings' => ['limits' => ['cpu' => 8]],
    ]);

    $response->assertOk()->assertJsonPath('data.name', 'Renamed');

    expect($preset->refresh()->settings)->toBe(['limits' => ['cpu' => 8]]);
});

it('lets a preset keep its own name on update', function (): void {
    $preset = ServerPreset::factory()->create(['name' => 'Unchanged']);

    $this->actingAs($this->admin)->putJson("/api/admin/server-presets/{$preset->uuid}", [
        'name' => 'Unchanged',
        'settings' => ['limits' => ['cpu' => 1]],
    ])->assertOk();
});

it('refuses a duplicate name', function (): void {
    ServerPreset::factory()->create(['name' => 'Taken']);

    $this->actingAs($this->admin)->postJson('/api/admin/server-presets', [
        'name' => 'Taken',
        'settings' => ['limits' => ['cpu' => 1]],
    ])->assertStatus(422)->assertJsonValidationErrors('name');
});

it('can delete a preset', function (): void {
    $preset = ServerPreset::factory()->create();

    $this->actingAs($this->admin)
        ->deleteJson("/api/admin/server-presets/{$preset->uuid}")
        ->assertNoContent();

    expect(ServerPreset::query()->count())->toBe(0);
});

it('denies a non-admin', function (): void {
    $user = User::factory()->create(['is_root_admin' => false]);

    $this->actingAs($user)->getJson('/api/admin/server-presets')->assertForbidden();
});

it('round-trips a preset that carries extra disks', function (): void {
    $node = Node::factory()->create();
    $storage = Storage::factory()->create();

    $this->actingAs($this->admin)->postJson('/api/admin/server-presets', [
        'name' => 'Two volumes',
        'settings' => [
            'node_id' => $node->id,
            'limits' => ['disks' => [
                ['storage_id' => $storage->id, 'size' => 25 * 1024 ** 3],
                ['storage_id' => $storage->id, 'size' => 50 * 1024 ** 3],
            ]],
        ],
    ])->assertCreated();

    $this->actingAs($this->admin)->getJson('/api/admin/server-presets')
        ->assertOk()
        ->assertJsonPath('data.0.settings.limits.disks.0.size', 25 * 1024 ** 3)
        ->assertJsonPath('data.0.settings.limits.disks.1.storage_id', $storage->id);
});

it('records only the fields a preset update changed', function (): void {
    $preset = ServerPreset::factory()->create(['name' => 'Before']);

    $this->travel(5)->seconds();

    $this->actingAs($this->admin)->putJson("/api/admin/server-presets/{$preset->uuid}", [
        'name' => 'After',
        'description' => $preset->description,
        'settings' => $preset->settings,
    ])->assertOk();

    expect(AuditLog::query()->forEvent(AuditEvent::ADMIN_SERVER_PRESET_UPDATED)->sole()->properties['changed'])
        ->toBe(['name']);
});

it('saves node tags, lowercased, as the placement', function (): void {
    $this->actingAs($this->admin)->postJson('/api/admin/server-presets', [
        'name' => 'Frankfurt',
        'settings' => ['node_tags' => ['FRA ', 'nvme'], 'limits' => ['cpu' => 2]],
    ])->assertCreated()
        ->assertJsonPath('data.settings.node_tags', ['fra', 'nvme']);
});

it('saves tags for the server, lowercased', function (): void {
    $this->actingAs($this->admin)->postJson('/api/admin/server-presets', [
        'name' => 'No mail',
        'settings' => ['tags' => ['NoMail '], 'limits' => ['cpu' => 2]],
    ])->assertCreated()
        ->assertJsonPath('data.settings.tags', ['nomail'])
        ->assertJsonPath('data.settings.node_tags', null);

    $this->actingAs($this->admin)->postJson('/api/admin/server-presets', [
        'name' => 'Bad tag',
        'settings' => ['tags' => ['no mail']],
    ])->assertJsonValidationErrorFor('settings.tags.0');
});

it('keeps an empty tag list, which means any node', function (): void {
    $this->actingAs($this->admin)->postJson('/api/admin/server-presets', [
        'name' => 'Anywhere',
        'settings' => ['node_tags' => [], 'limits' => ['cpu' => 2]],
    ])->assertCreated();

    expect(ServerPreset::query()->where('name', 'Anywhere')->sole()->settings)
        ->toBe(['node_tags' => [], 'limits' => ['cpu' => 2]]);
});

it('refuses a preset that names both a node and node tags', function (): void {
    $node = Node::factory()->create();

    $this->actingAs($this->admin)->postJson('/api/admin/server-presets', [
        'name' => 'Both',
        'settings' => ['node_id' => $node->id, 'node_tags' => ['fra']],
    ])->assertStatus(422)->assertJsonValidationErrors('settings.node_tags');
});

it('says that the network of one node does not go with node tags', function (): void {
    $interface = NetworkInterface::factory()->create();

    $errors = $this->actingAs($this->admin)
        ->postJson('/api/admin/server-presets', [
            'name' => 'Tagged',
            'settings' => ['node_tags' => ['fra'], 'limits' => ['network_interface_id' => $interface->id]],
        ])
        ->assertUnprocessable()
        ->json('errors');

    expect($errors)->toBe([
        'settings.node_tags' => ['A storage, network interface or extra disk belongs to one node. Name that node instead of node tags.'],
    ]);
});

it('returns the image a preset saved', function (): void {
    $preset = ServerPreset::factory()->create([
        'settings' => ['image_uuid' => 'image-uuid', 'image_group_uuid' => 'group-uuid'],
    ]);

    $this->actingAs($this->admin)->getJson("/api/admin/server-presets/{$preset->uuid}")
        ->assertOk()
        ->assertJsonPath('data.settings.image_uuid', 'image-uuid')
        ->assertJsonPath('data.settings.image_group_uuid', 'group-uuid');
});

it('changes the settings of a preset and keeps its uuid', function (): void {
    $preset = ServerPreset::factory()->create(['settings' => ['limits' => ['cpu' => 2]]]);

    $this->actingAs($this->admin)->putJson("/api/admin/server-presets/{$preset->uuid}", [
        'name' => $preset->name,
        'settings' => ['limits' => ['cpu' => 4, 'memory' => 4 * 1024 ** 3]],
    ])->assertOk()
        ->assertJsonPath('data.uuid', $preset->uuid)
        ->assertJsonPath('data.settings.limits.cpu', 4);

    expect($preset->fresh()->settings)->toBe(['limits' => ['cpu' => 4, 'memory' => 4 * 1024 ** 3]]);
});
