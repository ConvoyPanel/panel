<?php

use App\Models\ISO;
use App\Models\User;
use Illuminate\Support\Facades\Storage;

beforeEach(fn () => Storage::fake('artifacts'));

/** An uploaded ISO on the panel's disk, last written `$hoursAgo`. */
function storedISO(string $digit, int $hoursAgo): string
{
    $path = ISO::uploadPath(str_repeat($digit, 64));
    Storage::disk('artifacts')->put($path, 'iso');
    touch(Storage::disk('artifacts')->path($path), now()->subHours($hoursAgo)->getTimestamp());

    return $path;
}

it('deletes an uploaded ISO that was never added, a day later', function (): void {
    $abandoned = storedISO('a', 25);
    $recent = storedISO('b', 2);
    $added = storedISO('c', 25);
    ISO::factory()->create(['url' => null, 'path' => $added]);
    // Disk images share the disk.
    Storage::disk('artifacts')->put('image.qcow2', 'image');
    touch(Storage::disk('artifacts')->path('image.qcow2'), now()->subYear()->getTimestamp());

    $this->artisan('maintenance:prune-image-uploads')->assertSuccessful();

    Storage::disk('artifacts')->assertMissing($abandoned);
    Storage::disk('artifacts')->assertExists([$recent, $added, 'image.qcow2']);
});

it('starts the day again when the same ISO is uploaded again', function (): void {
    Storage::fake('local');
    // The start of an ISO 9660 disc: its volume descriptor is in the 17th sector.
    $disc = str_pad(str_repeat("\0", 32769).'CD001', 40_000, 'a');
    $path = ISO::uploadPath(hash('sha256', $disc));
    Storage::disk('artifacts')->put($path, $disc);
    touch(Storage::disk('artifacts')->path($path), now()->subDays(3)->getTimestamp());

    $uuid = $this->actingAs(User::factory()->create(['is_root_admin' => true]))
        ->postJson('/api/admin/isos/uploads', ['file_name' => 'debian.iso', 'size' => strlen($disc)])
        ->assertCreated()
        ->json('data.uuid');
    $this->call('PUT', "/api/admin/isos/uploads/{$uuid}", server: [
        'HTTP_UPLOAD_OFFSET' => '0', 'CONTENT_LENGTH' => (string) strlen($disc), 'HTTP_ACCEPT' => 'application/json',
    ], content: $disc)->assertOk();
    $this->postJson("/api/admin/isos/uploads/{$uuid}/finalize")->assertOk()->assertJsonPath('data.path', $path);

    $this->artisan('maintenance:prune-image-uploads')->assertSuccessful();

    Storage::disk('artifacts')->assertExists($path);
});
