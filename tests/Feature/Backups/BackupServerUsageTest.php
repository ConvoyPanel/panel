<?php

use App\Models\Backup;
use App\Models\Storage;

beforeEach(function (): void {
    [, , $server] = createServerModel();
    $this->server = $server;
    $this->storage = Storage::factory()->create(['pve_type' => 'pbs', 'remote_target' => 'pbs.example.com/backups/west']);
});

/** One of the server's backups, taken at the given hour. Sizes in GiB. */
function backupAt(int $hour, float $size, ?float $added, array $extra = []): Backup
{
    return Backup::factory()->for(test()->server)->create([
        'storage_id' => test()->storage->id,
        'file_name' => sprintf('vm/100/2026-12-24T%02d:00:00Z', $hour),
        'size' => $size * 1024 ** 3,
        'added_size' => $added === null ? null : $added * 1024 ** 3,
        'is_locked' => false,
        ...$extra,
    ]);
}

function countedGib(): float
{
    return test()->server->nonFailedBackupSize() / 1024 ** 3;
}

it('counts what a backup added, and the full size where that is not known', function (): void {
    backupAt(1, 40, 12);
    backupAt(2, 40, 1);
    backupAt(3, 40, null);

    expect(countedGib())->toBe(53.0)
        ->and($this->storage->fresh()->backup_usage)->toBe(53 * 1024 ** 3)
        ->and(Storage::withUsageSums()->find($this->storage->id)->backup_usage)->toBe(53 * 1024 ** 3);
});

it('keeps counting a deleted backup for the next one, which still uses its data', function (): void {
    $first = backupAt(1, 40, 12);
    $second = backupAt(2, 40, 1);
    backupAt(3, 40, 2);

    expect($first->sizeFreedByDeletion())->toBe(0);
    $first->delete();

    expect(countedGib())->toBe(15.0)->and($second->fresh()->added_size)->toBe(13 * 1024 ** 3);
});

it('never counts more than the full size for one backup', function (): void {
    $first = backupAt(1, 40, 30);
    $second = backupAt(2, 40, 25);

    expect($first->sizeFreedByDeletion())->toBe(15 * 1024 ** 3);
    $first->delete();

    expect(countedGib())->toBe(40.0)->and($second->fresh()->added_size)->toBe(40 * 1024 ** 3);
});

it('frees all of the newest backup, and everything with the last one', function (): void {
    $first = backupAt(1, 40, 12);
    backupAt(2, 40, 1)->delete();

    expect(countedGib())->toBe(12.0);

    $first->delete();

    expect(countedGib())->toBe(0.0);
});

it('hands on only to a backup of the same guest in the same place', function (array $other): void {
    $first = backupAt(1, 40, 12);
    $second = backupAt(2, 40, 1, $other);

    $first->delete();

    expect($second->fresh()->added_size)->toBe(1024 ** 3);
})->with([
    'another guest, before the server moved' => [fn () => ['file_name' => 'vm/101/2026-12-24T02:00:00Z']],
    'another storage' => [fn () => ['storage_id' => Storage::factory()->create(['pve_type' => 'pbs', 'remote_target' => 'pbs.example.com/backups/east'])->id]],
    'one that failed' => [fn () => ['error_code' => 'other']],
]);

it('finds the next one through another node with the same namespace', function (): void {
    $first = backupAt(1, 40, 12);
    $elsewhere = Storage::factory()->create(['pve_type' => 'pbs', 'remote_target' => $this->storage->remote_target]);
    $second = backupAt(2, 40, 1, ['storage_id' => $elsewhere->id]);

    $first->delete();

    expect($second->fresh()->added_size)->toBe(13 * 1024 ** 3);
});

it('leaves the files of an ordinary storage alone', function (): void {
    $first = backupAt(1, 12, null, ['file_name' => 'vzdump-qemu-100-2026_12_24-01_00_00.vma.zst']);
    backupAt(2, 13, null, ['file_name' => 'vzdump-qemu-100-2026_12_24-02_00_00.vma.zst']);

    expect($first->sizeFreedByDeletion())->toBe(12 * 1024 ** 3);
    $first->delete();

    expect(countedGib())->toBe(13.0);
});

it('counts a missing backup for the next one too, once', function (): void {
    $first = backupAt(1, 40, 12);
    $second = backupAt(2, 40, 1);

    $first->markMissing();
    expect(countedGib())->toBe(13.0);

    // It is back, and its data is still counted for the second.
    $first->update(['missing_since' => null]);
    expect(countedGib())->toBe(13.0);

    $first->markMissing();
    $first->delete();
    expect(countedGib())->toBe(13.0)->and($second->fresh()->added_size)->toBe(13 * 1024 ** 3);
});

it('is what the list of backups shows and sorts by', function (): void {
    backupAt(1, 40, 12, ['name' => 'first']);
    backupAt(2, 40, 1, ['name' => 'second']);
    backupAt(3, 40, null, ['name' => 'unknown']);

    $response = $this->actingAs($this->server->user)
        ->getJson("/api/client/v1/servers/{$this->server->uuid}/backups?sort=size")
        ->assertOk()
        ->assertJsonPath('meta.backup_size', 53 * 1024 ** 3);

    expect($response->json('data.*.name'))->toBe(['second', 'first', 'unknown'])
        ->and($response->json('data.*.added_size'))->toBe([1024 ** 3, 12 * 1024 ** 3, null]);
});
