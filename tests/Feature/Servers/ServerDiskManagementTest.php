<?php

use App\Enums\Server\ServerLifecycle;
use App\Models\ServerDisk;
use App\Models\Storage;
use Illuminate\Support\Facades\Http;

const BYTES_PER_GIB = 1024 * 1024 * 1024;

/**
 * fakeProxmox + an empty storage-status list so the capacity closures in the
 * disk requests fail open (live free unknown → allow). Capacity *enforcement*
 * is unit-tested in HasSufficientDiskSpaceTest; here we exercise the endpoints.
 */
function fakeProxmoxWithStorage(array $overrides = []): void
{
    fakeProxmox($overrides + ['*/storage' => Http::response(['data' => []], 200)]);
}

it('lists a server\'s disks ordered by index', function (): void {
    [, , $server] = createServerModel();
    ServerDisk::factory()->for($server)->create(['is_primary' => true, 'disk_index' => 0, 'interface' => 'scsi0']);
    ServerDisk::factory()->for($server)->secondary()->create(['disk_index' => 1]);

    $this->actingAs(admin())
        ->getJson("/api/admin/servers/{$server->uuid}/disks")
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.is_primary', true)
        ->assertJsonPath('data.1.is_primary', false);
});

it('fills in the primary disk\'s slot from the guest for a server built before it was recorded', function (): void {
    fakeProxmox();
    [, , $server] = createServerModel();
    ServerDisk::factory()->for($server)->create(['is_primary' => true, 'disk_index' => 0]);

    // The fixture boots from sata0, and its ide0 is the cloud-init drive.
    $this->actingAs(admin())
        ->getJson("/api/admin/servers/{$server->uuid}/disks")
        ->assertOk()
        ->assertJsonPath('data.0.interface', 'sata0');

    // Kept, so the next read doesn't ask the node again.
    $this->actingAs(admin())->getJson("/api/admin/servers/{$server->uuid}/disks")->assertOk();
    expect(Http::recorded(fn ($request) => str_contains($request->url(), '/config')))->toHaveCount(1);
});

it('leaves the primary disk\'s slot empty on a server with no operating system yet', function (): void {
    [, , $server] = createServerModel();
    $server->update(['lifecycle' => ServerLifecycle::DEFERRED_OS_SELECTION]);
    ServerDisk::factory()->for($server)->create(['is_primary' => true, 'disk_index' => 0]);

    $this->actingAs(admin())
        ->getJson("/api/admin/servers/{$server->uuid}/disks")
        ->assertOk()
        ->assertJsonPath('data.0.interface', null);
});

it('adds a secondary disk and allocates it on Proxmox', function (): void {
    fakeProxmoxWithStorage();
    [, $node, $server] = createServerModel();
    $storage = Storage::factory()->create(['name' => 'fast-nvme']);
    $node->storages()->attach($storage);

    $this->actingAs(admin())
        ->postJson("/api/admin/servers/{$server->uuid}/disks", [
            'storage_id' => $storage->id,
            'size' => 50 * BYTES_PER_GIB,
        ])
        ->assertCreated()
        ->assertJsonPath('data.is_primary', false);

    // A new secondary row exists, allocated on the first free scsi slot (the
    // fixture has no scsi disks) via the STORAGE:SIZE_GiB syntax.
    $disk = $server->disks()->where('is_primary', false)->firstOrFail();
    expect($disk->interface)->toBe('scsi0');

    Http::assertSent(fn ($request) => str_contains($request->url(), '/config')
        && $request->method() === 'POST'
        && ($request['scsi0'] ?? null) === 'fast-nvme:50,discard=on,ssd=1');
});

it('grows a secondary disk that is already on the VM', function (): void {
    // The disk lives on scsi1 in the live config and the row records it.
    fakeProxmoxWithStorage(['*/config' => Http::response(
        serverConfigFixture(['scsi1' => 'nvme:vm-1-disk-1,size=10G']),
        200,
    )]);
    [, , $server] = createServerModel();
    $storage = Storage::factory()->create(['name' => 'nvme']);
    $disk = ServerDisk::factory()->for($server)->for($storage)->secondary()->create([
        'size' => 10 * BYTES_PER_GIB,
        'interface' => 'scsi1',
    ]);

    $this->actingAs(admin())
        ->patchJson("/api/admin/servers/{$server->uuid}/disks/{$disk->id}", [
            'size' => 20 * BYTES_PER_GIB,
        ])
        ->assertOk()
        ->assertJsonPath('data.size', 20 * BYTES_PER_GIB);

    // The PVE resize endpoint was hit and the row grew.
    Http::assertSent(fn ($request) => str_contains($request->url(), '/resize'));
    expect((int) $disk->refresh()->size)->toBe(20 * BYTES_PER_GIB);
});

it('updates only the row when a pending (unbuilt) disk is resized', function (): void {
    fakeProxmoxWithStorage();
    [, , $server] = createServerModel();
    $disk = ServerDisk::factory()->for($server)->secondary()->create([
        'size' => 10 * BYTES_PER_GIB,
        'interface' => null,
    ]);

    $this->actingAs(admin())
        ->patchJson("/api/admin/servers/{$server->uuid}/disks/{$disk->id}", [
            'size' => 30 * BYTES_PER_GIB,
        ])
        ->assertOk();

    expect((int) $disk->refresh()->size)->toBe(30 * BYTES_PER_GIB);
    Http::assertNotSent(fn ($request) => str_contains($request->url(), '/resize'));
});

it('rejects shrinking a disk', function (): void {
    fakeProxmoxWithStorage();
    [, , $server] = createServerModel();
    $disk = ServerDisk::factory()->for($server)->secondary()->create([
        'size' => 20 * BYTES_PER_GIB,
        'interface' => 'scsi1',
    ]);

    $this->actingAs(admin())
        ->patchJson("/api/admin/servers/{$server->uuid}/disks/{$disk->id}", [
            'size' => 10 * BYTES_PER_GIB,
        ])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'cannot_shrink_disk');
});

it('rejects resizing the primary disk', function (): void {
    fakeProxmoxWithStorage();
    [, , $server] = createServerModel();
    $disk = ServerDisk::factory()->for($server)->create([
        'is_primary' => true,
        'size' => 20 * BYTES_PER_GIB,
        'interface' => 'scsi0',
    ]);

    $this->actingAs(admin())
        ->patchJson("/api/admin/servers/{$server->uuid}/disks/{$disk->id}", [
            'size' => 40 * BYTES_PER_GIB,
        ])
        ->assertConflict()
        ->assertJsonPath('code', 'cannot_modify_primary_disk');
});

it('removes a secondary disk, detaching and purging its volume', function (): void {
    // Model the two-step PVE removal: `delete=scsiN` only detaches (the volume
    // reappears as `unused0`), which a second `delete=unused0` then destroys.
    // A closure fake (not a sequence) so it's robust to request count/order.
    $detached = false;
    Http::fake([
        '*/config' => function ($request) use (&$detached) {
            if ($request->method() === 'POST') {
                if (($request['delete'] ?? null) === 'scsi1') {
                    $detached = true;
                }

                return Http::response(['data' => 'ok'], 200);
            }

            // Before detach the disk is on scsi1; after, it lingers as unused0.
            return Http::response(serverConfigFixture(
                $detached ? ['unused0' => 'nvme:vm-1-disk-1'] : ['scsi1' => 'nvme:vm-1-disk-1,size=10G'],
            ), 200);
        },
        '*/tasks/*/status' => Http::response(taskStatusFixture()),
        '*' => Http::response(['data' => 'dummy-upid'], 200),
    ]);
    [, , $server] = createServerModel();
    $storage = Storage::factory()->create(['name' => 'nvme']);
    $disk = ServerDisk::factory()->for($server)->for($storage)->secondary()->create([
        'size' => 10 * BYTES_PER_GIB,
        'interface' => 'scsi1',
    ]);

    $this->actingAs(admin())
        ->deleteJson("/api/admin/servers/{$server->uuid}/disks/{$disk->id}")
        ->assertNoContent();

    // Detached the interface, then destroyed the freed unused0 volume.
    Http::assertSent(fn ($request) => $request->method() === 'POST'
        && ($request['delete'] ?? null) === 'scsi1');
    Http::assertSent(fn ($request) => $request->method() === 'POST'
        && ($request['delete'] ?? null) === 'unused0');
    expect(ServerDisk::find($disk->id))->toBeNull();
});

it('removes an unbuilt secondary disk without touching Proxmox', function (): void {
    fakeProxmox();
    [, , $server] = createServerModel();
    $disk = ServerDisk::factory()->for($server)->secondary()->create([
        'interface' => null,
    ]);

    $this->actingAs(admin())
        ->deleteJson("/api/admin/servers/{$server->uuid}/disks/{$disk->id}")
        ->assertNoContent();

    expect(ServerDisk::find($disk->id))->toBeNull();
    Http::assertNothingSent();
});

it('rejects removing the primary disk', function (): void {
    fakeProxmox();
    [, , $server] = createServerModel();
    $disk = ServerDisk::factory()->for($server)->create([
        'is_primary' => true,
        'interface' => 'scsi0',
    ]);

    $this->actingAs(admin())
        ->deleteJson("/api/admin/servers/{$server->uuid}/disks/{$disk->id}")
        ->assertConflict()
        ->assertJsonPath('code', 'cannot_modify_primary_disk');

    expect(ServerDisk::find($disk->id))->not->toBeNull();
});

it('scopes the disk to its server (cross-server is a 404)', function (): void {
    fakeProxmoxWithStorage();
    [, , $serverA] = createServerModel();
    [, , $serverB] = createServerModel();
    $diskB = ServerDisk::factory()->for($serverB)->secondary()->create([
        'size' => 10 * BYTES_PER_GIB,
        'interface' => 'scsi1',
    ]);

    $this->actingAs(admin())
        ->patchJson("/api/admin/servers/{$serverA->uuid}/disks/{$diskB->id}", [
            'size' => 20 * BYTES_PER_GIB,
        ])
        ->assertNotFound();
});

it('forbids a non-admin from managing disks', function (): void {
    [$owner, , $server] = createServerModel();
    $storage = Storage::factory()->create();

    $this->actingAs($owner)
        ->postJson("/api/admin/servers/{$server->uuid}/disks", [
            'storage_id' => $storage->id,
            'size' => 10 * BYTES_PER_GIB,
        ])
        ->assertForbidden();
});

it('only records a disk added before the server has a guest', function (): void {
    fakeProxmoxWithStorage();
    [, $node, $server] = createServerModel();
    $server->update(['lifecycle' => ServerLifecycle::DEFERRED_OS_SELECTION]);

    $this->actingAs(admin())
        ->postJson("/api/admin/servers/{$server->uuid}/disks", ['storage_id' => $server->storage_id, 'size' => BYTES_PER_GIB])
        ->assertCreated()
        ->assertJsonPath('data.interface', null);

    Http::assertNotSent(fn ($request) => str_contains($request->url(), '/config'));
});

it('forgets a disk the node would not allocate, and says why', function (): void {
    fakeProxmoxWithStorage([
        '*/config' => fn ($request) => Http::response($request->method() === 'POST' ? ['data' => 'UPID:config'] : serverConfigFixture()),
        '*/tasks/*/status' => Http::response(taskStatusFixture(['exitstatus' => 'no space left'])),
    ]);
    [, , $server] = createServerModel();

    $this->actingAs(admin())
        ->postJson("/api/admin/servers/{$server->uuid}/disks", ['storage_id' => $server->storage_id, 'size' => BYTES_PER_GIB])
        ->assertServiceUnavailable()
        ->assertJsonPath('code', 'disk_update_failed')
        ->assertJsonPath('message', "Proxmox couldn't change the disks: no space left");

    expect($server->disks()->where('is_primary', false)->exists())->toBeFalse();
});

it('will not take a storage from another node', function (): void {
    fakeProxmoxWithStorage();
    [, , $server] = createServerModel();
    $elsewhere = Storage::factory()->create();

    $this->actingAs(admin())
        ->postJson("/api/admin/servers/{$server->uuid}/disks", ['storage_id' => $elsewhere->id, 'size' => BYTES_PER_GIB])
        ->assertJsonValidationErrors('storage_id');
});

it('waits for a moving disk before changing any other', function (): void {
    fakeProxmoxWithStorage();
    [, , $server] = createServerModel();
    $server->disks()->create([
        'storage_id' => $server->storage_id,
        'moving_to_storage_id' => Storage::factory()->create()->id,
        'size' => BYTES_PER_GIB,
        'interface' => 'sata0',
        'is_primary' => true,
        'disk_index' => 0,
    ]);
    $other = ServerDisk::factory()->for($server)->secondary()->create(['interface' => 'scsi1', 'disk_index' => 1]);
    $disks = "/api/admin/servers/{$server->uuid}/disks";

    $this->actingAs(admin());
    $this->postJson($disks, ['storage_id' => $server->storage_id, 'size' => BYTES_PER_GIB])->assertJsonPath('code', 'server_disks_busy');
    $this->patchJson("{$disks}/{$other->id}", ['size' => $other->size + BYTES_PER_GIB])->assertJsonPath('code', 'server_disks_busy');
    $this->deleteJson("{$disks}/{$other->id}")->assertConflict()->assertJsonPath('code', 'server_disks_busy');

    Http::assertNotSent(fn ($request) => $request->method() !== 'GET');
});

it('refuses a size that is not a whole number of GiB', function (int|string $size): void {
    fakeProxmoxWithStorage();
    [, $node, $server] = createServerModel();
    $storage = Storage::factory()->create();
    $node->storages()->attach($storage);
    $disk = ServerDisk::factory()->for($server)->secondary()->create([
        'disk_index' => 1, 'interface' => 'scsi1', 'storage_id' => $storage->id, 'size' => BYTES_PER_GIB,
    ]);
    $message = 'Must be a whole number of GiB, at least 1. 1 GiB is 1073741824 bytes.';

    $this->actingAs(admin());
    $this->postJson("/api/admin/servers/{$server->uuid}/disks", ['storage_id' => $storage->id, 'size' => $size])
        ->assertUnprocessable()
        ->assertJsonPath('errors.size.0', $message);
    $this->patchJson("/api/admin/servers/{$server->uuid}/disks/{$disk->id}", ['size' => $size])
        ->assertUnprocessable()
        ->assertJsonPath('errors.size.0', $message);

    expect($server->disks()->count())->toBe(1);
})->with([
    'GiB instead of bytes' => [50],
    'MiB instead of bytes' => [51200],
    'half a GiB more' => [50 * BYTES_PER_GIB + BYTES_PER_GIB / 2],
    'less than one' => [BYTES_PER_GIB / 2],
    'a fraction' => ['1073741824.5'],
]);
