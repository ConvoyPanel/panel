<?php

use App\Models\ISO;
use App\Models\User;
use Illuminate\Http\UploadedFile;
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

it('deletes an uploaded ISO that was never added, a day later', function () {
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

it('starts the day again when the same ISO is uploaded again', function () {
    $file = UploadedFile::fake()->createWithContent('debian.iso', 'debian');
    $path = ISO::uploadPath(hash('sha256', 'debian'));
    Storage::disk('artifacts')->put($path, 'debian');
    touch(Storage::disk('artifacts')->path($path), now()->subDays(3)->getTimestamp());

    $this->actingAs(User::factory()->create(['is_root_admin' => true]))
        ->post('/api/admin/isos/uploads', ['file' => $file], ['Accept' => 'application/json'])
        ->assertOk()
        ->assertJsonPath('path', $path);

    $this->artisan('maintenance:prune-image-uploads')->assertSuccessful();

    Storage::disk('artifacts')->assertExists($path);
});
