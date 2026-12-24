<?php

use App\Enums\Audit\AuditEvent;
use App\Enums\ImageIcon;
use App\Enums\Server\DeploymentType;
use App\Enums\Server\PowerState;
use App\Enums\Server\ServerFlagReason;
use App\Enums\Server\ServerLifecycle;
use App\Models\AuditLog;
use App\Models\Backup;
use App\Models\Server;
use App\Models\User;
use App\Services\Nodes\GuestStateCache;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

beforeEach(fn () => Cache::flush());

it('returns cached guest power state in the admin server list', function () {
    [$_owner, $node, $server] = createServerModel();
    $admin = User::factory()->create(['is_root_admin' => true]);

    app(GuestStateCache::class)->put($node, [$server->vmid => PowerState::RUNNING->value]);

    $this->actingAs($admin)
        ->getJson('/api/admin/servers')
        ->assertOk()
        ->assertJsonPath('items.0.id', $server->id)
        ->assertJsonPath('items.0.powerState', PowerState::RUNNING->value);
});

it('names each server\'s owner in the admin server list only', function () {
    [$owner, $_, $server] = createServerModel();
    $admin = User::factory()->create(['is_root_admin' => true]);

    $this->actingAs($admin)
        ->getJson('/api/admin/servers')
        ->assertOk()
        ->assertJsonPath('items.0.id', $server->id)
        ->assertJsonPath('items.0.owner.id', $owner->id)
        ->assertJsonPath('items.0.owner.name', $owner->name);

    $this->actingAs($owner)
        ->getJson('/api/client/servers')
        ->assertOk()
        ->assertJsonMissingPath('items.0.owner');
});

it('names each server\'s image in the server lists', function () {
    [$owner, $_, $server] = createServerModel();
    $image = installableImage();
    $server->update(['image_definition_id' => $image->id]);
    $admin = User::factory()->create(['is_root_admin' => true]);

    $this->actingAs($admin)
        ->getJson('/api/admin/servers')
        ->assertOk()
        ->assertJsonPath('items.0.image.uuid', $image->uuid)
        ->assertJsonPath('items.0.image.name', $image->name);

    $this->actingAs($owner)
        ->getJson('/api/client/servers')
        ->assertOk()
        ->assertJsonPath('items.0.image.uuid', $image->uuid);
});

it('sends the server\'s image and its logo on the server\'s own page', function () {
    [$owner, $_, $server] = createServerModel();
    $image = installableImage();
    $image->group->update(['icon' => ImageIcon::DEBIAN]);
    $server->update(['image_definition_id' => $image->id]);
    $admin = User::factory()->create(['is_root_admin' => true]);

    $this->actingAs($admin)
        ->getJson("/api/admin/servers/{$server->id}")
        ->assertOk()
        ->assertJsonPath('data.image.name', $image->name)
        ->assertJsonPath('data.image.icon', ImageIcon::DEBIAN->value);

    $this->actingAs($owner)
        ->getJson("/api/client/servers/{$server->uuid}")
        ->assertOk()
        ->assertJsonPath('data.image.name', $image->name)
        ->assertJsonPath('data.image.icon', ImageIcon::DEBIAN->value);
});

it('lets a root admin send a power command to any server', function () {
    fakeProxmox();

    // The admin is deliberately NOT the server's owner — the admin surface is
    // scoped to is_root_admin, not ownership.
    [$_owner, $_, $server] = createServerModel();
    $admin = User::factory()->create(['is_root_admin' => true]);

    $this->actingAs($admin)
        ->postJson("/api/admin/servers/{$server->uuid}/power", ['command' => 'start'])
        ->assertNoContent();

    Http::assertSent(
        fn ($request) => str_contains($request->url(), '/status/start')
            && $request->method() === 'POST',
    );
});

it('lets a root admin read any server state', function () {
    fakeProxmox([
        '*/status/current' => Http::response(['data' => [
            'status' => 'running',
            'uptime' => 3600,
            'cpu' => 0.25,
            'maxmem' => 2147483648,
            'mem' => 1073741824,
        ]], 200),
    ]);

    [$_owner, $_, $server] = createServerModel();
    $admin = User::factory()->create(['is_root_admin' => true]);

    $this->actingAs($admin)
        ->getJson("/api/admin/servers/{$server->uuid}/state")
        ->assertOk()
        ->assertJsonPath('data.powerState', PowerState::RUNNING->value);
});

it('rejects a non-admin from the admin power endpoint', function () {
    fakeProxmox();

    // Even the server's own owner must not reach the ADMIN surface; the admin
    // route group is gated by AdminAuthenticate (is_root_admin only).
    [$owner, $_, $server] = createServerModel();

    $this->actingAs($owner)
        ->postJson("/api/admin/servers/{$server->uuid}/power", ['command' => 'start'])
        ->assertForbidden();

    Http::assertNothingSent();
});

it('validates the power command', function () {
    fakeProxmox();

    [$_owner, $_, $server] = createServerModel();
    $admin = User::factory()->create(['is_root_admin' => true]);

    $this->actingAs($admin)
        ->postJson("/api/admin/servers/{$server->uuid}/power", ['command' => 'explode'])
        ->assertUnprocessable();

    Http::assertNothingSent();
});

it('updates build limits and server bandwidth overrides without touching addresses', function () {
    fakeProxmox([
        '*/firewall/ipset' => Http::response(['data' => []], 200),
    ]);

    [$_owner, $node, $server] = createServerModel();
    $admin = User::factory()->create(['is_root_admin' => true]);

    $node->update([
        'overage_penalty' => ['action' => 'disconnect', 'rate' => null],
    ]);

    $response = $this->actingAs($admin)->patchJson(
        "/api/admin/servers/{$server->uuid}/settings/build",
        [
            'cpu' => $server->cpu,
            'memory' => $server->memory,
            'disk' => $server->disk,
            'backup_count_limit' => 8,
            'backup_size_limit' => 50 * 1024 * 1024,
            'bandwidth_limit' => 500 * 1024 * 1024,
            'bandwidth_usage' => 25 * 1024 * 1024,
            'speed_limit' => 100_000_000,
            'overage_penalty' => [
                'action' => 'throttle',
                'rate' => 10_000_000,
            ],
        ],
    );

    $response->assertOk()
        ->assertJsonPath('data.backupCountLimit', 8)
        ->assertJsonPath('data.speedLimit', 100_000_000)
        ->assertJsonPath('data.overagePenalty.action', 'throttle')
        ->assertJsonPath('data.overagePenalty.rate', 10_000_000)
        ->assertJsonPath('data.node.overagePenalty.action', 'disconnect');

    $server->refresh();

    expect($server->backup_count_limit)->toBe(8)
        ->and($server->backup_size_limit)->toBe(50 * 1024 * 1024)
        ->and($server->bandwidth_limit)->toBe(500 * 1024 * 1024)
        ->and($server->bandwidth_usage)->toBe(25 * 1024 * 1024)
        ->and($server->speed_limit)->toBe(100_000_000)
        ->and($server->overage_penalty?->rate)->toBe(10_000_000);
});

/**
 * The build form's fields at the server's current values, with `$overrides` on top.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function buildPayload(Server $server, array $overrides = []): array
{
    return [
        'cpu' => $server->cpu,
        'memory' => $server->memory,
        'disk' => $server->disk,
        'backup_count_limit' => $server->backup_count_limit,
        'backup_size_limit' => $server->backup_size_limit,
        'bandwidth_limit' => $server->bandwidth_limit,
        ...$overrides,
    ];
}

function fakeStorageFree(string $name, int $avail): array
{
    return ['*/storage' => Http::response(['data' => [[
        'storage' => $name,
        'total' => $avail * 2,
        'used' => $avail,
        'avail' => $avail,
        'enabled' => 1,
        'active' => 1,
        'shared' => 0,
        'content' => 'images,rootdir',
    ]]], 200)];
}

it('grows the primary disk when its storage has room', function () {
    [$_owner, $_node, $server] = createServerModel();
    $server->storage->update(['reserved_bytes' => 0]);
    $server->disks()->create(['storage_id' => $server->storage_id, 'size' => $server->disk, 'is_primary' => true, 'disk_index' => 0]);
    fakeProxmox([
        ...fakeStorageFree($server->storage->name, 100 * 1024 ** 3),
        '*/firewall/ipset' => Http::response(['data' => []], 200),
    ]);
    $admin = User::factory()->create(['is_root_admin' => true]);
    $grown = $server->disk + 1024 ** 3;

    $this->actingAs($admin)
        ->patchJson("/api/admin/servers/{$server->uuid}/settings/build", buildPayload($server, ['disk' => $grown]))
        ->assertOk();

    expect($server->fresh()->disk)->toBe($grown)
        ->and($server->primaryDisk()->first()->size)->toBe($grown);
});

it('refuses to grow the primary disk past its storage free space', function () {
    [$_owner, $_node, $server] = createServerModel();
    $server->storage->update(['reserved_bytes' => 0]);
    fakeProxmox(fakeStorageFree($server->storage->name, 1024 ** 3));
    $admin = User::factory()->create(['is_root_admin' => true]);

    $this->actingAs($admin)
        ->patchJson("/api/admin/servers/{$server->uuid}/settings/build", buildPayload($server, ['disk' => $server->disk + 2 * 1024 ** 3]))
        ->assertJsonValidationErrors('disk');
});

it('refuses to shrink the primary disk', function () {
    [$_owner, $_node, $server] = createServerModel();
    fakeProxmox();
    $admin = User::factory()->create(['is_root_admin' => true]);

    $this->actingAs($admin)
        ->patchJson("/api/admin/servers/{$server->uuid}/settings/build", buildPayload($server, ['disk' => $server->disk - 1]))
        ->assertJsonValidationErrors('disk');
});

it('ignores a vmid or lifecycle sent with the general settings', function () {
    [$_owner, $_node, $server] = createServerModel();
    $admin = User::factory()->create(['is_root_admin' => true]);
    $vmid = $server->vmid;

    $this->actingAs($admin)->patchJson("/api/admin/servers/{$server->uuid}", [
        'name' => 'renamed',
        'vmid' => $vmid + 1,
        'lifecycle' => 'installing',
    ])->assertOk();

    $server->refresh();
    expect($server->name)->toBe('renamed')
        ->and($server->vmid)->toBe($vmid)
        ->and($server->lifecycle)->toBe(ServerLifecycle::READY);
});

it('clears a server speed cap and overage override back to inherited defaults', function () {
    fakeProxmox([
        '*/firewall/ipset' => Http::response(['data' => []], 200),
    ]);

    [$_owner, $_node, $server] = createServerModel();
    $admin = User::factory()->create(['is_root_admin' => true]);

    $server->update([
        'speed_limit' => 25_000_000,
        'overage_penalty' => ['action' => 'disconnect', 'rate' => null],
    ]);

    $this->actingAs($admin)->patchJson(
        "/api/admin/servers/{$server->uuid}/settings/build",
        [
            'cpu' => $server->cpu,
            'memory' => $server->memory,
            'disk' => $server->disk,
            'backup_count_limit' => $server->backup_count_limit,
            'backup_size_limit' => $server->backup_size_limit,
            'bandwidth_limit' => $server->bandwidth_limit,
            'bandwidth_usage' => 0,
            'speed_limit' => null,
            'overage_penalty' => null,
        ],
    )->assertOk()
        ->assertJsonPath('data.speedLimit', null)
        ->assertJsonPath('data.overagePenalty', null);

    expect($server->refresh()->speed_limit)->toBeNull()
        ->and($server->overage_penalty)->toBeNull();
});

// The Build & limits page sends usage only when it was edited. The usage sync
// adds to it between loading the page and saving it, so a save without it must
// leave the stored count alone.
it('keeps a server\'s bandwidth usage when a build update leaves it out', function () {
    fakeProxmox([
        '*/firewall/ipset' => Http::response(['data' => []], 200),
    ]);

    [$_owner, $_node, $server] = createServerModel();
    $admin = User::factory()->create(['is_root_admin' => true]);
    $server->update(['bandwidth_usage' => 387_254_820]);

    $this->actingAs($admin)->patchJson(
        "/api/admin/servers/{$server->uuid}/settings/build",
        [
            'cpu' => $server->cpu + 1,
            'memory' => $server->memory,
            'disk' => $server->disk,
            'backup_count_limit' => $server->backup_count_limit,
            'backup_size_limit' => $server->backup_size_limit,
            'bandwidth_limit' => $server->bandwidth_limit,
            'speed_limit' => null,
            'overage_penalty' => null,
        ],
    )->assertOk();

    expect($server->refresh()->bandwidth_usage)->toBe(387_254_820);
});

it('hides the flag reason from the owning client', function () {
    [$owner, $_, $server] = createServerModel();
    $server->forceFill([
        'flagged_at' => now(),
        'flag_reason' => ServerFlagReason::UNREGISTERED_NODE,
        'flag_properties' => ['vmid' => 150, 'node' => 'pve9'],
    ])->save();

    // The properties name physical nodes; the owner sees none of the fields.
    $this->actingAs($owner)
        ->getJson("/api/client/servers/{$server->uuid}")
        ->assertOk()
        ->assertJsonPath('data.flaggedAt', null)
        ->assertJsonPath('data.flagReason', null)
        ->assertJsonPath('data.flagProperties', null);

    $admin = User::factory()->create(['is_root_admin' => true]);

    $this->actingAs($admin)
        ->getJson("/api/admin/servers/{$server->uuid}")
        ->assertOk()
        ->assertJsonPath('data.flagReason', 'unregistered_node')
        ->assertJsonPath('data.flagProperties.node', 'pve9');
});

it('records only the fields a server update changed', function () {
    [$_owner, $_, $server] = createServerModel();

    $this->travel(5)->seconds();

    $this->actingAs(admin())
        ->patchJson("/api/admin/servers/{$server->uuid}", ['name' => 'Renamed'])
        ->assertOk();

    expect(AuditLog::query()->forEvent(AuditEvent::ADMIN_SERVER_UPDATED)->sole()->properties['changed'])
        ->toBe(['name']);
});

it('records only the limits a build update changed', function () {
    fakeProxmox([
        '*/firewall/ipset' => Http::response(['data' => []], 200),
    ]);

    [$_owner, $_, $server] = createServerModel();
    $server->refresh();

    $this->travel(5)->seconds();

    $this->actingAs(admin())->patchJson(
        "/api/admin/servers/{$server->uuid}/settings/build",
        [
            'cpu' => $server->cpu,
            'memory' => $server->memory,
            'disk' => $server->disk,
            'backup_count_limit' => $server->backup_count_limit + 1,
            'backup_size_limit' => $server->backup_size_limit,
            'bandwidth_limit' => $server->bandwidth_limit,
            'bandwidth_usage' => $server->bandwidth_usage,
            'speed_limit' => $server->speed_limit,
            'overage_penalty' => null,
        ],
    )->assertOk();

    expect(AuditLog::query()->forEvent(AuditEvent::ADMIN_SERVER_BUILD_UPDATED)->sole()->properties['changed'])
        ->toBe(['backup_count_limit']);
});

it('filters the admin server list by status', function () {
    [$owner, $node, $failed] = createServerModel();
    $failed->forceFill(['lifecycle' => ServerLifecycle::INSTALL_FAILED])->save();

    $makeServer = fn (array $attributes = []) => Server::factory()->create([
        'user_id' => $owner->id,
        'node_id' => $node->id,
        ...$attributes,
    ]);

    $healthy = $makeServer();
    $waiting = $makeServer(['lifecycle' => ServerLifecycle::DEFERRED_OS_SELECTION]);
    $restoring = $makeServer(['lifecycle' => ServerLifecycle::RESTORING_BACKUP]);
    $deleting = $makeServer(['lifecycle' => ServerLifecycle::DELETING]);
    $suspended = $makeServer(['suspended_at' => now()]);
    $flagged = $makeServer(['flagged_at' => now(), 'flag_reason' => ServerFlagReason::UNREGISTERED_NODE]);

    $admin = User::factory()->create(['is_root_admin' => true]);
    $ids = fn (string $query) => collect(
        $this->actingAs($admin)->getJson('/api/admin/servers?'.$query)->assertOk()->json('items'),
    )->pluck('id')->sort()->values()->all();

    expect($ids('filter[status]=failed'))->toBe([$failed->id])
        ->and($ids('filter[status]=suspended'))->toBe([$suspended->id])
        ->and($ids('filter[status]=flagged'))->toBe([$flagged->id])
        ->and($ids('filter[status]=suspended,flagged'))->toBe(collect([$suspended->id, $flagged->id])->sort()->values()->all())
        // The stages the dashboard counts. A suspended server isn't ready.
        ->and($ids('filter[status]=ready'))->toBe([$healthy->id, $flagged->id])
        ->and($ids('filter[status]=waiting'))->toBe([$waiting->id])
        ->and($ids('filter[status]=restoring'))->toBe([$restoring->id])
        ->and($ids('filter[status]=deleting'))->toBe([$deleting->id])
        ->and($ids('filter[status]=installing'))->toBe([])
        ->and($ids('filter[status]=nonsense'))->toBe([]);
});

describe('deleting a server', function () {
    it('runs a failed deletion again', function () {
        Bus::fake();
        [, , $server] = createServerModel();
        $server->update(['lifecycle' => ServerLifecycle::DELETION_FAILED]);
        $admin = User::factory()->create(['is_root_admin' => true]);

        $this->actingAs($admin)
            ->deleteJson("/api/admin/servers/{$server->uuid}")
            ->assertNoContent();

        expect($server->fresh()->lifecycle)->toBe(ServerLifecycle::DELETING)
            ->and($server->deployments()->where('type', DeploymentType::DELETE)->count())->toBe(1);
    });

    it('removes a server whose deletion failed from Convoy without touching Proxmox', function () {
        Bus::fake();
        [, , $server] = createServerModel();
        $server->update(['lifecycle' => ServerLifecycle::DELETION_FAILED]);
        $admin = User::factory()->create(['is_root_admin' => true]);

        $this->actingAs($admin)
            ->deleteJson("/api/admin/servers/{$server->uuid}", ['no_purge' => true])
            ->assertNoContent();

        expect(Server::find($server->id))->toBeNull();
        Bus::assertNothingDispatched();
    });

    it('removes a server from Convoy without a purge while a backup is unfinished', function () {
        Bus::fake();
        [, , $server] = createServerModel();
        Backup::factory()->for($server)->create(['storage_id' => $server->storage_id, 'completed_at' => null]);
        $admin = User::factory()->create(['is_root_admin' => true]);

        $this->actingAs($admin)
            ->deleteJson("/api/admin/servers/{$server->uuid}", ['no_purge' => true])
            ->assertNoContent();

        expect(Server::find($server->id))->toBeNull()
            ->and(Backup::where('server_id', $server->id)->exists())->toBeFalse();
        Bus::assertNothingDispatched();
    });

    it('stops an unfinished backup when it deletes the server with its backups', function () {
        Bus::fake();
        [, , $server] = createServerModel();
        Backup::factory()->for($server)->create(['storage_id' => $server->storage_id, 'completed_at' => null]);
        $admin = User::factory()->create(['is_root_admin' => true]);

        $this->actingAs($admin)
            ->deleteJson("/api/admin/servers/{$server->uuid}")
            ->assertNoContent();

        // The purge's first step has it to do. How it stops one is in BackupArchiveTest.
        expect($server->fresh()->lifecycle)->toBe(ServerLifecycle::DELETING)
            ->and($server->deployments()->sole()->steps()->where('name', 'delete-backups')->sole()->progress_total)->toBe(2);
    });

    it('refuses while a deletion is still running', function () {
        Bus::fake();
        [, , $server] = createServerModel();
        $server->update(['lifecycle' => ServerLifecycle::DELETING]);
        $admin = User::factory()->create(['is_root_admin' => true]);

        $this->actingAs($admin)
            ->deleteJson("/api/admin/servers/{$server->uuid}")
            ->assertConflict();

        expect($server->deployments()->count())->toBe(0);
        Bus::assertNothingDispatched();
    });

    it('still blocks other actions on a server whose deletion failed', function () {
        [, , $server] = createServerModel();
        $server->update(['lifecycle' => ServerLifecycle::DELETION_FAILED]);
        $admin = User::factory()->create(['is_root_admin' => true]);

        $this->actingAs($admin)
            ->postJson("/api/admin/servers/{$server->uuid}/power", ['command' => 'start'])
            ->assertConflict();
    });
});

it('moves the day a server\'s bandwidth quota resets', function () {
    fakeProxmox(['*/firewall/ipset' => Http::response(['data' => []], 200)]);
    [, , $server] = createServerModel();

    $this->actingAs(User::factory()->create(['is_root_admin' => true]))
        ->patchJson("/api/admin/servers/{$server->uuid}/settings/build", buildPayload($server, ['bandwidth_reset_day' => 15]))
        ->assertOk()
        ->assertJsonPath('data.bandwidthResetDay', 15);

    $this->actingAs(User::factory()->create(['is_root_admin' => true]))
        ->patchJson("/api/admin/servers/{$server->uuid}/settings/build", buildPayload($server, ['bandwidth_reset_day' => 32]))
        ->assertJsonValidationErrorFor('bandwidth_reset_day');
});

// Two people on the settings page: each save carries only its own edit, so it doesn't put back
// what the other page had loaded.
it('leaves the limits a build update does not send as they are', function () {
    fakeProxmox(['*/firewall/ipset' => Http::response(['data' => []], 200)]);
    [, , $server] = createServerModel();
    $server->update([
        'backup_count_limit' => 3,
        'backup_size_limit' => 5 * 1024 ** 3,
        'bandwidth_limit' => 7 * 1024 ** 3,
        'speed_limit' => 25_000_000,
        'overage_penalty' => ['action' => 'disconnect', 'rate' => null],
    ]);
    $before = $server->refresh()->only(['memory', 'disk', 'backup_count_limit', 'backup_size_limit', 'bandwidth_limit', 'speed_limit']);

    $this->actingAs(admin())
        ->patchJson("/api/admin/servers/{$server->uuid}/settings/build", ['cpu' => $server->cpu + 1])
        ->assertOk();

    expect($server->refresh()->only(array_keys($before)))->toBe($before)
        ->and($server->overage_penalty)->not->toBeNull()
        ->and(AuditLog::query()->forEvent(AuditEvent::ADMIN_SERVER_BUILD_UPDATED)->sole()->properties['changed'])->toBe(['cpu']);

    $this->actingAs(admin())
        ->patchJson("/api/admin/servers/{$server->uuid}/settings/build", ['cpu' => null, 'bandwidth_limit' => null])
        ->assertJsonValidationErrors(['cpu', 'bandwidth_limit']);
});
