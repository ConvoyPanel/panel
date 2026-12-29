<?php

use App\Enums\Admin\AdminPermission;
use App\Enums\Audit\AuditEvent;
use App\Models\AuditLog;
use App\Models\Backup;
use App\Models\Cluster;
use App\Models\Node;
use App\Models\Server;
use App\Models\ServerDisk;
use App\Models\Storage;
use App\Models\StorageToNode;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;

beforeEach(function (): void {
    // The live-storage lookup is cached per node; keep tests independent since
    // RefreshDatabase resets sequences and node ids can repeat across tests.
    Cache::flush();

    $this->user = User::factory()->create(['is_root_admin' => true]);
    // A resolved scope, as registration's immediate poll leaves it: storing a
    // storage files the definition under the node's cluster.
    $this->node = Node::factory()->create([
        'cluster_id' => Cluster::factory()->standalone()->create()->id,
    ]);

    // 100 MiB reserve buffer.
    $this->storage = Storage::factory()->create([
        'reserved_bytes' => 100 * 1048576,
    ]);
    $this->node->storages()->attach($this->storage);
});

/** What Proxmox says about one storage, to the poll, which records it, and to the panel's own question. */
function fakeStorage(string $name, int $total, int $used, string $content = 'images,rootdir', string $status = 'available'): void
{
    Http::fake([
        '*/cluster/resources*' => Http::response([
            'data' => Node::query()->pluck('name')->map(fn (string $node) => [
                'type' => 'storage',
                'node' => $node,
                'storage' => $name,
                'maxdisk' => $total,
                'disk' => $used,
                'status' => $status,
                'plugintype' => 'dir',
                'shared' => 0,
                'content' => $content,
            ])->all(),
        ]),
    ]);

    StorageToNode::query()
        ->whereRelation('storage', 'name', $name)
        ->update(['discovered_total' => $total, 'discovered_used' => $used, 'discovered_at' => now()]);
}

it('draws the figures the poll recorded and derives untracked + free-for-convoy', function (): void {
    fakeStorage($this->storage->name, total: 1_000_000_000, used: 600_000_000);

    $response = $this->actingAs($this->user)->getJson(
        "/api/admin/nodes/{$this->node->id}/storages",
    );

    $response->assertOk();
    $row = $response->json('data.0');

    expect($row['online'])->toBeTrue();
    expect($row['physical_total'])->toBe(1_000_000_000);
    expect($row['physical_used'])->toBe(600_000_000);
    expect($row['physical_free'])->toBe(400_000_000);
    // No servers/backups/isos attached ⇒ Convoy committed nothing.
    expect($row['allocated_by_convoy'])->toBe(0);
    // Untracked = physicalUsed − committed = the base-system slice, made explicit.
    expect($row['untracked'])->toBe(600_000_000);
    // Free for Convoy = physicalFree − reserve (100 MiB).
    expect($row['free_for_convoy'])->toBe(400_000_000 - 100 * 1048576);
    expect($row['reserved_bytes'])->toBe(100 * 1048576);
});

it('falls back gracefully when the node is offline', function (): void {
    // Connection failure on the live lookup must not fail the whole list.
    Http::fake(fn () => throw new ConnectionException('node down'));

    $response = $this->actingAs($this->user)->getJson(
        "/api/admin/nodes/{$this->node->id}/storages",
    );

    $response->assertOk();
    $row = $response->json('data.0');

    expect($row['online'])->toBeFalse();
    // Never discovered either, so there is genuinely nothing to show.
    expect($row['capacity_source'])->toBe('unknown');
    expect($row['physical_total'])->toBeNull();
    expect($row['physical_used'])->toBeNull();
    expect($row['physical_free'])->toBeNull();
    expect($row['untracked'])->toBeNull();
    expect($row['free_for_convoy'])->toBeNull();
    // The Convoy-side record still renders.
    expect($row['name'])->toBe($this->storage->name);
    expect($row['reserved_bytes'])->toBe(100 * 1048576);
});

it('shows the last recorded capacity when the node is unreachable', function (): void {
    // The poll wrote these; the page used to go blank the moment live failed,
    // even though the figures were sitting right here. (The figures live on
    // this node's link -- capacity is observed per mount.)
    $this->storage->forceFill(['pve_type' => 'dir'])->save();
    $this->node->storages()->updateExistingPivot($this->storage->id, [
        'discovered_total' => 1_000_000_000,
        'discovered_used' => 600_000_000,
        'discovered_at' => now()->subMinutes(6),
    ]);

    Http::fake(fn () => throw new ConnectionException('node down'));

    $row = $this->actingAs($this->user)
        ->getJson("/api/admin/nodes/{$this->node->id}/storages")
        ->assertOk()
        ->json('data.0');

    expect($row['online'])->toBeFalse()
        ->and($row['capacity_source'])->toBe('recorded')
        ->and($row['physical_total'])->toBe(1_000_000_000)
        ->and($row['physical_used'])->toBe(600_000_000)
        ->and($row['physical_free'])->toBe(400_000_000)
        ->and($row['untracked'])->toBe(600_000_000)
        ->and($row['free_for_convoy'])->toBe(400_000_000 - 100 * 1048576)
        ->and($row['observed_at'])->not->toBeNull();

    // Asking the node here would make the page wait for a storage that hangs.
    Http::assertNothingSent();
});

it('lists what the node has without waiting for the storages themselves', function (): void {
    fakeStorage('hanging', total: 0, used: 0, status: 'unknown');

    $this->actingAs($this->user)
        ->getJson("/api/admin/nodes/{$this->node->id}/storages/proxmox")
        ->assertOk()
        ->assertJsonPath('data.0.name', 'hanging')
        ->assertJsonPath('data.0.online', false)
        ->assertJsonPath('data.0.stores_kvm', true);

    // `/nodes/{node}/storage` reads every storage, and one that hangs keeps a pvedaemon worker.
    Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/storage'));
});

it('says that the node is unreachable instead of failing', function (): void {
    Http::fake(fn () => throw new ConnectionException('cURL error 28: Connection timed out'));

    $this->actingAs($this->user)
        ->getJson("/api/admin/nodes/{$this->node->id}/storages/proxmox")
        ->assertServiceUnavailable()
        ->assertJsonPath('code', 'node_unreachable');
});

it('does not report untracked space on a thin backend', function (): void {
    // On lvmthin a 1 TiB disk that has written 40 GiB costs 40 GiB, so the
    // ledger legitimately exceeds physical bytes. Clamping the subtraction at
    // zero would present "nothing unaccounted for" as a finding rather than an
    // artifact of arithmetic that does not apply here.
    $this->storage->forceFill(['pve_type' => 'lvmthin'])->save();

    fakeStorage($this->storage->name, total: 1_000_000_000, used: 600_000_000);

    $row = $this->actingAs($this->user)
        ->getJson("/api/admin/nodes/{$this->node->id}/storages")
        ->assertOk()
        ->json('data.0');

    expect($row['is_thin'])->toBeTrue()
        ->and($row['untracked'])->toBeNull()
        // Everything else still reports -- only the invalid subtraction is withheld.
        ->and($row['physical_used'])->toBe(600_000_000)
        ->and($row['free_for_convoy'])->toBe(400_000_000 - 100 * 1048576);
});

it('treats a Proxmox Backup Server datastore as thin', function (): void {
    // Dedup, not thin provisioning -- but the same consequence for the maths,
    // and no PBS-specific handling anywhere to arrange it.
    $this->storage->forceFill(['pve_type' => 'pbs'])->save();

    fakeStorage($this->storage->name, total: 1_000_000_000, used: 600_000_000);

    $row = $this->actingAs($this->user)
        ->getJson("/api/admin/nodes/{$this->node->id}/storages")
        ->assertOk()
        ->json('data.0');

    expect($row['is_thin'])->toBeTrue()
        ->and($row['untracked'])->toBeNull();
});

it('still reports untracked space on a thick backend', function (): void {
    $this->storage->forceFill(['pve_type' => 'dir'])->save();

    fakeStorage($this->storage->name, total: 1_000_000_000, used: 600_000_000);

    $row = $this->actingAs($this->user)
        ->getJson("/api/admin/nodes/{$this->node->id}/storages")
        ->assertOk()
        ->json('data.0');

    expect($row['is_thin'])->toBeFalse()
        ->and($row['untracked'])->toBe(600_000_000);
});

it('deletes a storage and its node pivot', function (): void {
    $this->actingAs($this->user)
        ->deleteJson("/api/admin/nodes/{$this->node->id}/storages/{$this->storage->id}")
        ->assertNoContent();

    $this->assertDatabaseMissing('storages', [
        'id' => $this->storage->id,
    ]);
    $this->assertDatabaseMissing('storage_to_node', [
        'node_id' => $this->node->id,
        'storage_id' => $this->storage->id,
    ]);
});

it('does not delete a storage through an unrelated node', function (): void {
    $otherNode = Node::factory()->create();

    $this->actingAs($this->user)
        ->deleteJson("/api/admin/nodes/{$otherNode->id}/storages/{$this->storage->id}")
        ->assertNotFound();

    $this->assertDatabaseHas('storages', [
        'id' => $this->storage->id,
    ]);
    $this->assertDatabaseHas('storage_to_node', [
        'node_id' => $this->node->id,
        'storage_id' => $this->storage->id,
    ]);
});

it('detaches a shared storage instead of deleting it off every node', function (): void {
    $other = Node::factory()->create();
    $other->storages()->attach($this->storage);

    $this->actingAs($this->user)
        ->deleteJson("/api/admin/nodes/{$this->node->id}/storages/{$this->storage->id}")
        ->assertNoContent();

    // Still registered, just not here. Removing it from one node's list is not a
    // statement about the pool itself.
    expect(Storage::find($this->storage->id))->not->toBeNull()
        ->and($this->node->storages()->count())->toBe(0)
        ->and($other->storages()->count())->toBe(1);
});

it('deletes a storage outright when only one node reaches it', function (): void {
    $this->actingAs($this->user)
        ->deleteJson("/api/admin/nodes/{$this->node->id}/storages/{$this->storage->id}")
        ->assertNoContent();

    expect(Storage::find($this->storage->id))->toBeNull();
});

it('keeps a storage that holds a server\'s disk', function (): void {
    $server = Server::factory()->create(['node_id' => $this->node->id, 'name' => 'web-1', 'storage_id' => $this->storage->id]);
    $url = "/api/admin/nodes/{$this->node->id}/storages/{$this->storage->id}";

    $this->actingAs($this->user)->deleteJson($url)
        ->assertConflict()
        ->assertJsonPath('code', 'storage_in_use')
        ->assertJsonPath('message', 'Servers have a disk on this storage: web-1. Move or delete them first.');

    // A second disk counts just as much as the one it boots from.
    $server->update(['storage_id' => Storage::factory()->create()->id]);
    $disk = ServerDisk::factory()->create(['server_id' => $server->id, 'storage_id' => $this->storage->id]);
    $this->deleteJson($url)->assertConflict();

    $disk->delete();
    $this->deleteJson($url)->assertNoContent();
});

it('takes a shared storage off a node when only another node\'s servers use it', function (): void {
    $other = Node::factory()->create();
    $other->storages()->attach($this->storage);
    Server::factory()->create(['node_id' => $other->id, 'storage_id' => $this->storage->id]);

    $this->actingAs($this->user)
        ->deleteJson("/api/admin/nodes/{$other->id}/storages/{$this->storage->id}")
        ->assertConflict();
    $this->deleteJson("/api/admin/nodes/{$this->node->id}/storages/{$this->storage->id}")
        ->assertNoContent();
});

it('asks before it deletes a storage with backups', function (): void {
    $server = Server::factory()->create(['node_id' => $this->node->id]);
    Backup::factory()->count(2)->create(['server_id' => $server->id, 'storage_id' => $this->storage->id, 'completed_at' => now(), 'is_locked' => true]);
    // Nothing is lost with one that failed.
    Backup::factory()->create(['server_id' => $server->id, 'storage_id' => $this->storage->id, 'completed_at' => now(), 'error_code' => 'timeout']);
    $url = "/api/admin/nodes/{$this->node->id}/storages/{$this->storage->id}";

    $this->actingAs($this->user)
        ->getJson("/api/admin/storages/{$this->storage->id}/consumers")
        ->assertJsonPath('data.restorable_backups', 2)
        ->assertJsonPath('data.restorable_backup_servers', 1);

    $this->deleteJson($url)
        ->assertConflict()
        ->assertJsonPath('code', 'storage_has_backups');
    expect($this->storage->fresh())->not->toBeNull();

    $this->deleteJson($url, ['delete_backups' => true])->assertNoContent();

    expect($this->storage->fresh())->toBeNull()
        ->and(Backup::query()->count())->toBe(0)
        ->and(AuditLog::query()->where('event', AuditEvent::ADMIN_NODE_STORAGE_DELETED)->sole()->properties['backups'])->toBe(2);
});

it('takes the permission to delete backups when a storage has some', function (): void {
    $server = Server::factory()->create(['node_id' => $this->node->id]);
    $backup = Backup::factory()->create(['server_id' => $server->id, 'storage_id' => $this->storage->id, 'completed_at' => now()]);
    $url = "/api/admin/nodes/{$this->node->id}/storages/{$this->storage->id}";

    $this->actingAs(operator([AdminPermission::NODES_MANAGE]))
        ->deleteJson($url, ['delete_backups' => true])
        ->assertForbidden()
        ->assertJsonPath('code', 'permission_missing');
    expect($backup->fresh())->not->toBeNull();

    $backup->delete();
    $this->deleteJson($url, ['delete_backups' => true])->assertNoContent();
});

it('keeps a storage while a backup to it is running', function (): void {
    $server = Server::factory()->create(['node_id' => $this->node->id]);
    Backup::factory()->create(['server_id' => $server->id, 'storage_id' => $this->storage->id, 'completed_at' => null]);

    $this->actingAs($this->user)
        ->deleteJson("/api/admin/nodes/{$this->node->id}/storages/{$this->storage->id}", ['delete_backups' => true])
        ->assertConflict()
        ->assertJsonPath('code', 'backup_in_progress');
});

it('takes a shared storage with backups off a node without asking', function (): void {
    Node::factory()->create()->storages()->attach($this->storage);
    $server = Server::factory()->create(['node_id' => $this->node->id]);
    Backup::factory()->create(['server_id' => $server->id, 'storage_id' => $this->storage->id, 'completed_at' => now()]);

    $this->actingAs($this->user)
        ->deleteJson("/api/admin/nodes/{$this->node->id}/storages/{$this->storage->id}")
        ->assertNoContent();

    expect(Backup::query()->count())->toBe(1);
});

it('orders backups per node rather than across all of them', function (): void {
    // The response re-reads live capacity; the node being offline is irrelevant
    // to ordering and keeps this test about the pivot writes.
    Http::fake(fn () => throw new ConnectionException('node down'));

    // One pool reachable from two nodes: a drag on one must not reorder the other.
    $other = Node::factory()->create();
    $second = Storage::factory()->create(['pve_content' => 'images,backup']);
    $this->storage->update(['pve_content' => 'images,backup']);

    $this->node->storages()->attach($second);
    $other->storages()->attach($this->storage);
    $other->storages()->attach($second);

    StorageToNode::query()->where('node_id', $other->id)
        ->update(['backup_order' => 99]);

    $this->actingAs($this->user)
        ->putJson("/api/admin/nodes/{$this->node->id}/storages/backup-order", [
            'ids' => [$second->id, $this->storage->id],
        ])
        ->assertOk();

    $onThisNode = StorageToNode::query()->where('node_id', $this->node->id)->pluck('backup_order', 'storage_id');
    expect((int) $onThisNode[$second->id])->toBe(1)
        ->and((int) $onThisNode[$this->storage->id])->toBe(2);

    // The other node's preferences are untouched.
    expect(
        StorageToNode::query()->where('node_id', $other->id)->pluck('backup_order')->unique()->all()
    )->toBe([99]);
});

it('names the other nodes a shared storage reaches', function (): void {
    $peer = Node::factory()->create(['display_name' => 'pve-2']);
    $peer->storages()->attach($this->storage);
    fakeStorage($this->storage->name, total: 100, used: 20);

    $row = $this->actingAs($this->user)
        ->getJson("/api/admin/nodes/{$this->node->id}/storages")
        ->assertOk()
        ->json('data.0');

    // The node being viewed is excluded -- it is not "shared with" itself.
    expect($row['shared_with'])->toBe([['id' => $peer->id, 'name' => 'pve-2']]);
});

it('reports no other nodes for a storage only this one reaches', function (): void {
    fakeStorage($this->storage->name, total: 100, used: 20);

    $row = $this->actingAs($this->user)
        ->getJson("/api/admin/nodes/{$this->node->id}/storages")
        ->assertOk()
        ->json('data.0');

    expect($row['shared_with'])->toBe([]);
});

it('creates a storage without a display name', function (): void {
    // `display_name` used to be required when the operator ticked "shareable".
    // That flag is gone -- whether a storage is shared is Proxmox's answer, and
    // it is not known at registration because nothing has polled yet.
    fakeStorage('new-pool', total: 100, used: 20);

    $this->actingAs($this->user)
        ->postJson("/api/admin/nodes/{$this->node->id}/storages", [
            'name' => 'new-pool',
            'size' => 100 * 1048576,
        ])
        ->assertCreated()
        ->assertJsonPath('data.name', 'new-pool')
        ->assertJsonPath('data.display_name', null);

    expect($this->node->storages()->where('name', 'new-pool')->exists())->toBeTrue();
});

it('still bounds the display name it is given', function (): void {
    fakeStorage('new-pool', total: 100, used: 20);

    $this->actingAs($this->user)
        ->postJson("/api/admin/nodes/{$this->node->id}/storages", [
            'display_name' => str_repeat('a', 41),
            'name' => 'new-pool',
            'size' => 100 * 1048576,
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors('display_name');
});

it('takes the content types from Proxmox, not from the request', function (): void {
    // The request used to carry six booleans. Nothing stops a caller sending
    // them still, and the one thing that must not happen is Convoy believing a
    // storage holds backups when PVE will refuse the write.
    fakeStorage('new-pool', total: 100, used: 20, content: 'images,vztmpl');

    $this->actingAs($this->user)
        ->postJson("/api/admin/nodes/{$this->node->id}/storages", [
            'name' => 'new-pool',
            'size' => 100 * 1048576,
            'stores_backups' => true,
            'stores_kvm' => false,
        ])
        ->assertCreated()
        ->assertJsonPath('data.stores_kvm', true)
        ->assertJsonPath('data.stores_lxc_templates', true)
        ->assertJsonPath('data.stores_backups', false);

    expect(Storage::query()->where('name', 'new-pool')->sole())
        ->stores_kvm->toBeTrue()
        ->stores_lxc_templates->toBeTrue()
        ->stores_backups->toBeFalse();
});

it('will not let an update rewrite the content types', function (): void {
    fakeStorage($this->storage->name, total: 100, used: 20);
    $this->storage->update(['pve_content' => 'images']);

    $this->actingAs($this->user)
        ->putJson("/api/admin/nodes/{$this->node->id}/storages/{$this->storage->id}", [
            'name' => $this->storage->name,
            'size' => 100 * 1048576,
            'description' => 'still just a disk',
            'stores_backups' => true,
            'stores_kvm' => false,
        ])
        ->assertOk()
        ->assertJsonPath('data.description', 'still just a disk');

    expect($this->storage->refresh())
        ->stores_kvm->toBeTrue()
        ->stores_backups->toBeFalse();
});

it('records only the fields a storage update changed', function (): void {
    fakeStorage($this->storage->name, total: 100, used: 20);
    $this->storage->update(['description' => null]);

    $this->travel(5)->seconds();

    $this->actingAs($this->user)
        ->putJson("/api/admin/nodes/{$this->node->id}/storages/{$this->storage->id}", [
            'name' => $this->storage->name,
            'display_name' => $this->storage->display_name,
            'size' => $this->storage->size,
            'reserved_bytes' => $this->storage->reserved_bytes,
            'description' => 'Fast pool',
        ])
        ->assertOk();

    expect(AuditLog::query()->forEvent(AuditEvent::ADMIN_NODE_STORAGE_UPDATED)->sole()->properties['changed'])
        ->toBe(['description']);
});

it('sets a storage overallocation and keeps it out of automatic placement', function (): void {
    fakeStorage($this->storage->name, total: 100, used: 20);

    $this->actingAs($this->user)
        ->putJson("/api/admin/nodes/{$this->node->id}/storages/{$this->storage->id}", [
            'name' => $this->storage->name,
            'size' => $this->storage->size,
            'description' => 'thin pool',
            'overallocate' => 50,
            'is_placement_target' => false,
        ])
        ->assertOk()
        ->assertJsonPath('data.overallocate', 50)
        ->assertJsonPath('data.is_placement_target', false);
});

it('sets the limits of a local storage for the node they are edited on', function (): void {
    $peer = Node::factory()->create(['cluster_id' => $this->node->cluster_id]);
    $peer->storages()->attach($this->storage);
    $this->storage->update(['is_pve_shared' => false]);
    fakeStorage($this->storage->name, total: 1_000_000_000, used: 0);

    $this->actingAs($this->user)
        ->putJson("/api/admin/nodes/{$this->node->id}/storages/{$this->storage->id}", [
            'name' => $this->storage->name,
            'size' => $this->storage->size,
            'reserved_bytes' => 5,
            'overallocate' => 20,
        ])
        ->assertOk()
        ->assertJsonPath('data.reserved_bytes', 5)
        ->assertJsonPath('data.overallocate', 20);

    expect($this->storage->refresh())
        ->reserved_bytes->toBe(100 * 1048576)
        ->settingsOn($peer)->reserved_bytes->toBe(100 * 1048576)
        ->and($this->actingAs($this->user)->getJson("/api/admin/nodes/{$this->node->id}/storages")->json('data.0.reserved_bytes'))->toBe(5)
        ->and(AuditLog::query()->where('event', AuditEvent::ADMIN_NODE_STORAGE_UPDATED)->sole()->properties['changed'])
        ->toContain('reserved_bytes', 'overallocate');
});

it('keeps the limits given when a second node adds a local storage the first already has', function (): void {
    $this->storage->update(['is_pve_shared' => false, 'cluster_id' => $this->node->cluster_id]);
    $peer = Node::factory()->create(['cluster_id' => $this->node->cluster_id]);
    fakeStorage($this->storage->name, total: 1_000_000_000, used: 0);

    $this->actingAs($this->user)
        ->postJson("/api/admin/nodes/{$peer->id}/storages", ['name' => $this->storage->name, 'size' => 1_000_000_000, 'reserved_bytes' => 7])
        ->assertSuccessful()
        ->assertJsonPath('data.reserved_bytes', 7);

    expect($this->storage->refresh()->settingsOn($this->node)['reserved_bytes'])->toBe(100 * 1048576);
});
