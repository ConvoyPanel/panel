<?php

use App\Enums\Admin\AdminPermission;
use App\Models\Backup;
use App\Models\ISO;
use App\Models\Node;
use App\Models\Server;
use App\Models\ServerDisk;
use App\Models\Storage;
use App\Models\User;

beforeEach(function (): void {
    $this->admin = User::factory()->create(['is_root_admin' => true]);
    $this->node = Node::factory()->create();
    $this->storage = Storage::factory()->create(['pve_content' => 'images']);
    $this->node->storages()->attach($this->storage);
});

it('lists what is occupying the storage, largest first', function (): void {
    $small = Server::factory()->for($this->node)->for($this->admin)->create(['name' => 'small']);
    $large = Server::factory()->for($this->node)->for($this->admin)->create(['name' => 'large']);

    ServerDisk::factory()->for($small)->create(['storage_id' => $this->storage->id, 'size' => 1024 * 1024 * 1024]);
    ServerDisk::factory()->for($large)->create(['storage_id' => $this->storage->id, 'size' => 8 * 1024 * 1024 * 1024]);

    $names = $this->actingAs($this->admin)
        ->getJson("/api/admin/storages/{$this->storage->id}/consumers")
        ->assertOk()
        ->json('data.servers.*.name');

    expect($names)->toBe(['large', 'small']);
});

it('gives the owner\'s email only to a role that may see accounts', function (): void {
    $server = Server::factory()->for($this->node)->for($this->admin)->create();
    ServerDisk::factory()->for($server)->create(['storage_id' => $this->storage->id]);
    $owner = fn (User $viewer) => $this->actingAs($viewer)
        ->getJson("/api/admin/storages/{$this->storage->id}/consumers")->assertOk()->json('data.servers.0.owner');

    expect($owner(operator([AdminPermission::NODES_READ])))->toBeNull()
        ->and($owner(operator([AdminPermission::NODES_READ, AdminPermission::USERS_READ])))->toBe($this->admin->email);
});

it('sums a server that has several disks here rather than listing it twice', function (): void {
    $server = Server::factory()->for($this->node)->for($this->admin)->create(['name' => 'two-disks']);
    ServerDisk::factory()->for($server)->create(['storage_id' => $this->storage->id, 'size' => 1024 * 1024 * 1024]);
    ServerDisk::factory()->for($server)->create(['storage_id' => $this->storage->id, 'size' => 2 * 1024 * 1024 * 1024]);

    $rows = $this->actingAs($this->admin)
        ->getJson("/api/admin/storages/{$this->storage->id}/consumers")
        ->assertOk()
        ->json('data.servers');

    expect($rows)->toHaveCount(1)
        // MiB in the database, bytes on the wire, like every other capacity figure.
        ->and($rows[0]['size'])->toBe(3 * 1024 * 1024 * 1024);
});

it('gives a backup on a backup server the size it added', function (): void {
    $server = Server::factory()->for($this->node)->for($this->admin)->create();
    Backup::factory()->for($server)->create(['storage_id' => $this->storage->id, 'size' => 40 * 1024 ** 3, 'added_size' => 1024 ** 3]);

    $this->actingAs($this->admin)
        ->getJson("/api/admin/storages/{$this->storage->id}/consumers")
        ->assertOk()
        ->assertJsonPath('data.backups.0.size', 1024 ** 3);
});

it('marks a locked backup as not deletable', function (): void {
    $server = Server::factory()->for($this->node)->for($this->admin)->create();
    Backup::factory()->for($server)->create([
        'storage_id' => $this->storage->id,
        'is_locked' => true,
        'size' => 512 * 1024 * 1024,
    ]);

    $row = $this->actingAs($this->admin)
        ->getJson("/api/admin/storages/{$this->storage->id}/consumers")
        ->assertOk()
        ->json('data.backups.0');

    expect($row['deletable'])->toBeFalse();
});

it('does not attribute ISOs to a storage', function (): void {
    // An ISO belongs to the library, not to a storage: a node fetches one when
    // someone mounts it, and that copy is a cache PVE owns. Reporting it here
    // would be claiming an allocation the panel never made.
    ISO::factory()->create(['name' => 'debian-12', 'size' => 700 * 1024 * 1024]);

    $consumers = $this->actingAs($this->admin)
        ->getJson("/api/admin/storages/{$this->storage->id}/consumers")
        ->assertOk()
        ->json('data');

    expect($consumers)->not->toHaveKey('isos');
});

it('requires an admin user', function (): void {
    $this->actingAs(User::factory()->create(['is_root_admin' => false]))
        ->getJson("/api/admin/storages/{$this->storage->id}/consumers")
        ->assertForbidden();
});
