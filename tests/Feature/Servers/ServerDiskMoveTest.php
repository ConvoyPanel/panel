<?php

use App\Enums\Audit\AuditEvent;
use App\Enums\Server\ServerLifecycle;
use App\Jobs\Server\FinishDiskMoveJob;
use App\Models\AuditLog;
use App\Models\ServerDisk;
use App\Models\Storage;
use App\Models\User;
use App\Services\Proxmox\Server\ProxmoxActivityClient;
use App\Services\Servers\DiskMoveService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    $this->admin = User::factory()->create(['is_root_admin' => true]);
    [, $this->node, $this->server] = createServerModel();
    $this->server->update(['lifecycle' => ServerLifecycle::READY]);
    $this->target = Storage::factory()->create(['name' => 'fast', 'pve_content' => 'images']);
    $this->node->storages()->attach($this->target);
    $this->disk = ServerDisk::factory()->create([
        'server_id' => $this->server->id,
        'storage_id' => $this->server->storage_id,
        'interface' => 'scsi0',
        'is_primary' => true,
        'size' => 10 * 1024 ** 3,
    ]);
    $this->url = "/api/admin/servers/{$this->server->uuid}/disks/{$this->disk->id}/move";
});

it('starts the copy, and moves the disk and the server once Proxmox has finished', function (): void {
    Queue::fake();
    fakeProxmox([
        '*/storage' => Http::response(['data' => []]),
        '*/move_disk' => Http::response(['data' => 'UPID:move']),
    ]);

    $this->actingAs($this->admin)->postJson($this->url, ['storage_id' => $this->target->id])
        ->assertStatus(202)
        ->assertJsonPath('data.moving_to_storage_name', 'fast');

    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/move_disk')
        && $request['disk'] === 'scsi0' && $request['storage'] === 'fast' && $request['delete'] === 1);
    Queue::assertPushed(FinishDiskMoveJob::class);
    expect($this->disk->refresh()->storage_id)->not->toBe($this->target->id)
        ->and(AuditLog::query()->forEvent(AuditEvent::ADMIN_SERVER_DISK_MOVED)->sole()->properties['to'])->toBe('fast');

    // A second move, or a resize, waits for this one.
    $this->actingAs($this->admin)->postJson($this->url, ['storage_id' => $this->target->id])
        ->assertJsonValidationErrors(['storage_id' => 'This disk is already being moved.']);

    Http::fake(['*/tasks/*/status' => Http::response(taskStatusFixture())]);
    (new FinishDiskMoveJob($this->disk, 'UPID:move'))->handle(app(ProxmoxActivityClient::class), app(DiskMoveService::class));

    expect($this->disk->refresh())
        ->storage_id->toBe($this->target->id)
        ->moving_to_storage_id->toBeNull()
        ->and($this->server->refresh()->storage_id)->toBe($this->target->id);
});

it('leaves the disk where it was when the copy fails', function (): void {
    $this->disk->update(['moving_to_storage_id' => $this->target->id]);
    $from = $this->disk->storage_id;
    Http::fake(['*/tasks/*/status' => Http::response(taskStatusFixture(['exitstatus' => 'storage full']))]);

    (new FinishDiskMoveJob($this->disk, 'UPID:move'))->handle(app(ProxmoxActivityClient::class), app(DiskMoveService::class));

    expect($this->disk->refresh())
        ->storage_id->toBe($from)
        ->moving_to_storage_id->toBeNull();
});

it('refuses a storage on another node, or the one the disk is on', function (): void {
    fakeProxmox(['*/storage' => Http::response(['data' => []])]);
    $elsewhere = Storage::factory()->create(['pve_content' => 'images']);

    $this->actingAs($this->admin)->postJson($this->url, ['storage_id' => $elsewhere->id])
        ->assertJsonValidationErrors(['storage_id' => "{$elsewhere->name} isn't on this server's node."]);

    $this->actingAs($this->admin)->postJson($this->url, ['storage_id' => $this->disk->storage_id])
        ->assertJsonValidationErrors(['storage_id' => 'The disk is already on this storage.']);
});
