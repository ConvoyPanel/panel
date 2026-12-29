<?php

use App\Enums\Server\BackupCompressionType;
use App\Enums\Server\BackupMode;
use App\Models\Backup;
use App\Models\Storage;
use App\Models\StorageToNode;
use App\Models\User;
use App\Services\Backups\BackupCreationService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    Queue::fake();
    fakeProxmox();
    [, $this->node, $server] = createServerModel();
    $this->server = $server->fresh();
    $this->node->update(['last_seen_at' => now()]);
    $this->node->storages()->update(['pve_content' => 'images']);

    $this->storages = collect(['local' => 'dir', 'pbs' => 'pbs', 'share' => 'nfs'])->map(function (string $type, string $name) {
        $storage = Storage::factory()->create(['name' => $name, 'pve_type' => $type, 'pve_content' => 'backup']);
        $this->node->storages()->attach($storage, [
            'discovered_total' => 100 * 1024 ** 3, 'discovered_used' => 10 * 1024 ** 3, 'discovered_at' => now(),
        ]);

        return $storage;
    });
    $this->link = fn (string $name, array $values) => StorageToNode::query()
        ->where('node_id', $this->node->id)
        ->where('storage_id', $this->storages[$name]->id)
        ->update($values);

    $this->actingAs(User::factory()->create(['is_root_admin' => true]))
        ->putJson("/api/admin/nodes/{$this->node->id}/storages/backup-order", [
            'ids' => $this->storages->only('pbs', 'local', 'share')->sortBy(fn (Storage $storage) => array_search($storage->name, ['pbs', 'local', 'share']))->pluck('id')->values()->all(),
        ])->assertOk();
});

it('puts a backup on the first storage in the order', function (): void {
    $backup = app(BackupCreationService::class)->create($this->server, 'First', BackupMode::SNAPSHOT, BackupCompressionType::NONE);

    expect($backup->storage->name)->toBe('pbs');
    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/vzdump') && $request['storage'] === 'pbs');
});

it('keeps the order of each node to itself', function (): void {
    [, $other, $server] = createServerModel();
    $other->storages()->update(['pve_content' => 'images']);
    $other->storages()->attach($this->storages['share']);
    $other->storages()->attach($this->storages['pbs']);

    expect($server->fresh()->backupStorage()->name)->toBe('share')
        ->and($this->server->backupStorage()->name)->toBe('pbs');
});

it('skips a storage that can\'t take the backup', function (array $link): void {
    ($this->link)('pbs', $link);

    expect($this->server->backupStorage()->name)->toBe('local');
})->with([
    'unreachable' => fn () => ['offline_since' => now()->subMinute()],
    'off in Proxmox' => fn () => ['discovered_at' => now()->subHour()],
    'full' => fn () => ['discovered_used' => 100 * 1024 ** 3],
]);

it('counts what is kept free on a storage', function (): void {
    $this->storages['pbs']->update(['reserved_bytes' => 90 * 1024 ** 3]);

    expect($this->server->backupStorage()->name)->toBe('local');
});

it('skips a storage without room for a backup like the last one there', function (): void {
    $last = fn (string $storage, array $sizes) => Backup::factory()->create([
        'server_id' => $this->server->id, 'storage_id' => $this->storages[$storage]->id, 'completed_at' => now(), ...$sizes,
    ]);
    // Its full size doesn't fit, but a backup server only adds what changed.
    $last('pbs', ['size' => 200 * 1024 ** 3, 'added_size' => 1024 ** 3]);
    expect($this->server->backupStorage()->name)->toBe('pbs');

    ($this->link)('pbs', ['offline_since' => now()]);
    expect($this->server->backupStorage()->name)->toBe('local');

    $last('local', ['size' => 95 * 1024 ** 3]);
    ($this->link)('share', ['discovered_total' => 1024 ** 4]);
    expect($this->server->backupStorage()->name)->toBe('share');
});

it('trusts the order while nothing is known about the storages', function (): void {
    $this->node->update(['last_seen_at' => now()->subHour()]);
    ($this->link)('pbs', ['discovered_at' => now()->subHour(), 'discovered_used' => 100 * 1024 ** 3]);

    expect($this->server->fresh()->backupStorage()->name)->toBe('pbs');
});

it('tries the first storage when no storage works, so that the backup says why it failed', function (): void {
    foreach (['pbs', 'local', 'share'] as $name) {
        ($this->link)($name, ['offline_since' => now()]);
    }

    expect($this->server->backupStorage()->name)->toBe('pbs');
});

it('has no storage on a node without one for backups', function (): void {
    $this->node->storages()->update(['pve_content' => 'images']);

    expect($this->server->backupStorage())->toBeNull();
});
