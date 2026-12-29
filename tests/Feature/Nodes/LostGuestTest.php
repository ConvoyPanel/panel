<?php

use App\Data\Cluster\ServerResourceData;
use App\Enums\Server\DeploymentStatus;
use App\Enums\Server\DeploymentType;
use App\Enums\Server\ImportBlockReason;
use App\Enums\Server\MigrationDisposition;
use App\Enums\Server\ProgressMode;
use App\Enums\Server\ServerFlagReason;
use App\Enums\Server\ServerLifecycle;
use App\Enums\Server\VmidOwner;
use App\Models\Node;
use App\Models\Server;
use App\Models\ServerMigrationTransfer;
use App\Models\UnmanagedGuest;
use App\Services\Nodes\GuestStateCache;
use App\Services\Nodes\NodeChangePause;
use App\Services\Nodes\UnmanagedGuestService;
use App\Services\Servers\GuestIdentityService;
use App\Services\Servers\GuestImportService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

beforeEach(function (): void {
    Cache::flush();
    $this->uuid = Str::uuid()->toString();
    [$this->owner, $this->east, $this->server] = createServerModel();
    $this->server->update(['name' => 'shop', 'vmid' => 161, 'smbios_uuid' => $this->uuid]);
    $this->west = Node::factory()->create(['name' => 'us-west', 'display_name' => 'us-west']);
});

/** A poll of us-west that finds VM 161 with the UUID, or no VM, and the scan that follows it. */
function pollWest(?string $uuid): void
{
    Http::fake(['*/qemu/161/config' => Http::response(['data' => ['smbios1' => 'uuid='.Str::upper((string) $uuid).',manufacturer=QEMU']])]);
    $service = app(UnmanagedGuestService::class);

    $service->record(test()->west, null, collect($uuid === null ? [] : [ServerResourceData::fromRaw([
        'id' => 'qemu/161', 'name' => 'shop', 'status' => 'running', 'vmid' => 161, 'node' => 'us-west',
    ])]));
    $service->scan(test()->west);
}

/** A move to us-west that the panel was restored in the middle of. */
function beginMove(array $transfer = []): void
{
    test()->server->update(['lifecycle' => ServerLifecycle::MIGRATING]);
    ServerMigrationTransfer::create([
        'deployment_id' => test()->server->deployments()->create([
            'type' => DeploymentType::MIGRATE, 'status' => DeploymentStatus::RUNNING, 'should_start_on_completion' => true, 'requested_at' => now(),
        ])->id,
        'server_id' => test()->server->id,
        'source_node_id' => test()->east->id,
        'destination_node_id' => test()->west->id,
        'source_vmid' => 161,
        'destination_vmid' => 161,
        'destination_storage' => 'local-lvm',
        'disposition' => MigrationDisposition::Preserve,
        'was_running' => true,
        ...$transfer,
    ]);
}

it("lists the VMs with a missing server's UUID", function (): void {
    $location = ['node_id' => $this->west->id, 'node_name' => 'us-west', 'vmid' => 161, 'state' => 'running'];
    $path = "/api/admin/servers/{$this->server->uuid}";
    $this->actingAs(admin());
    pollWest($this->uuid);

    // Another VM with the UUID, such as one restored from a backup of it, says nothing yet.
    $this->getJson($path)->assertOk()->assertJsonPath('data.guest_locations', []);

    $this->server->raiseFlag(ServerFlagReason::GUEST_MISSING, []);
    app(GuestStateCache::class)->put($this->west, [161 => 'running']);

    $this->getJson($path)->assertJsonPath('data.guest_locations', [$location]);
    $this->getJson('/api/admin/node-changes/comparison')
        ->assertJsonPath('data.missing.0.name', 'shop')
        ->assertJsonPath('data.missing.0.guest_locations', [$location]);

    // An old backup of it that was restored by hand. Nothing says which of the two is current.
    UnmanagedGuest::query()->create(['node_id' => $this->east->id, 'vmid' => 9001, 'name' => 'shop', 'addresses' => [], 'smbios_uuid' => $this->uuid]);
    $copy = ['node_id' => $this->east->id, 'node_name' => $this->east->display_name, 'vmid' => 9001, 'state' => null];

    $this->getJson($path)->assertJsonPath('data.guest_locations', [$location, $copy]);
    $this->getJson('/api/admin/node-changes/comparison')->assertJsonPath('data.missing.0.guest_locations', [$location, $copy]);

    UnmanagedGuest::query()->where('vmid', 9001)->delete();
    pollWest(null);

    $this->getJson($path)->assertJsonPath('data.guest_locations', []);
});

it('goes by the UUID only', function (): void {
    $this->server->raiseFlag(ServerFlagReason::GUEST_MISSING, []);
    $this->actingAs(admin());
    pollWest(Str::uuid()->toString());

    $this->getJson("/api/admin/servers/{$this->server->uuid}")->assertJsonPath('data.guest_locations', []);

    $this->server->update(['smbios_uuid' => null]);
    UnmanagedGuest::query()->update(['smbios_uuid' => null]);

    $this->getJson("/api/admin/servers/{$this->server->uuid}")->assertJsonPath('data.guest_locations', []);
});

it("doesn't tell the customer", function (): void {
    $this->server->raiseFlag(ServerFlagReason::GUEST_MISSING, []);
    pollWest($this->uuid);

    $this->actingAs($this->owner)
        ->getJson("/api/client/v1/servers/{$this->server->uuid}")
        ->assertOk()
        ->assertJsonPath('data.is_guest_missing', true)
        ->assertJsonMissingPath('data.guest_locations');
});

it('finds the copy that an interrupted move left while changes are paused', function (array $transfer, array $onEast, ?int $foundOn): void {
    beginMove($transfer);
    app(NodeChangePause::class)->begin();
    app(GuestStateCache::class)->put($this->east, $onEast);
    pollWest($this->uuid);

    $data = $this->actingAs(admin())->getJson('/api/admin/node-changes/comparison')->assertOk()->json('data');

    expect($data['changing'])->toHaveCount(1)
        ->and($data['changing'][0]['guest_locations'][0]['vmid'] ?? null)->toBe($foundOn)
        // A copy that may be half made isn't one to import.
        ->and($data['unmanaged'])->toBe([]);
})->with([
    'the only VM' => [[], [100 => 'running'], 161],
    'a second one' => [[], [161 => 'running'], null],
    'one that the move goes on with' => [['source_destroy_requested_at' => '2026-12-24 09:00:00'], [], null],
]);

it('leaves a server alone whose failed move only has to go on', function (): void {
    beginMove(['source_destroy_requested_at' => now()]);
    $deployment = $this->server->deployments()->sole();
    $deployment->update(['status' => DeploymentStatus::FAILED, 'completed_at' => now()]);
    $deployment->steps()->create(['name' => 'rebind-network', 'position' => 1, 'status' => DeploymentStatus::FAILED, 'progress_mode' => ProgressMode::INDETERMINATE]);
    $this->server->update(['lifecycle' => ServerLifecycle::MIGRATION_FAILED]);
    $this->server->raiseFlag(ServerFlagReason::GUEST_MISSING, []);
    pollWest($this->uuid);

    $this->actingAs(admin())
        ->getJson("/api/admin/servers/{$this->server->uuid}")
        ->assertJsonPath('data.guest_locations', []);
});

it("doesn't keep the VMID of a failed move that can't go on", function (array $transfer, bool $isKept): void {
    beginMove(['source_destroy_requested_at' => now(), ...$transfer]);
    $this->server->deployments()->sole()->update(['status' => DeploymentStatus::FAILED, 'completed_at' => now()]);
    $this->server->update(['lifecycle' => ServerLifecycle::MIGRATION_FAILED]);
    pollWest($this->uuid);
    Http::fake(['*' => Http::response(['data' => []])]);

    expect(UnmanagedGuest::query()->count())->toBe($isKept ? 0 : 1)
        ->and(app(GuestImportService::class)->preview($this->west, 161)->blockReason === ImportBlockReason::VmidTaken)->toBe($isKept);
})->with([
    'one that can' => [[], true],
    'one of 6.0.0-alpha.8' => [['disposition' => null], false],
    'an earlier one of a server that has moved since' => [['source_vmid' => 140], false],
]);

it("leaves the copy of a move out of the VMs without a server when changes aren't paused", function (): void {
    beginMove();
    pollWest($this->uuid);

    expect(UnmanagedGuest::query()->count())->toBe(0);
});

it('offers the VM of an interrupted move for import only while changes are paused', function (): void {
    beginMove();
    app(GuestStateCache::class)->put($this->east, [100 => 'running']);
    pollWest($this->uuid);
    Http::fake(['*' => Http::response(['data' => []])]);
    $reason = fn () => app(GuestImportService::class)->preview($this->west, 161)->blockReason;

    expect($reason())->toBe(ImportBlockReason::VmidTaken);

    app(NodeChangePause::class)->begin();
    expect($reason())->not->toBe(ImportBlockReason::VmidTaken);

    app(GuestStateCache::class)->put($this->east, [161 => 'running']);
    expect($reason())->toBe(ImportBlockReason::VmidTaken);
});

it("recognizes the VM of an interrupted move once it's imported, and not as the old server's", function (): void {
    beginMove();
    pollWest($this->uuid);
    $imported = Server::factory()->create([
        'node_id' => $this->west->id,
        'storage_id' => $this->server->storage_id,
        'vmid' => 161,
        'smbios_uuid' => $this->uuid,
    ]);
    $identity = app(GuestIdentityService::class);

    expect($identity->identify($imported))->toBe(VmidOwner::THIS_SERVER)
        ->and($identity->identify($this->server, $this->west, 161))->toBe(VmidOwner::ANOTHER_GUEST);
});
