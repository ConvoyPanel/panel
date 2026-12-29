<?php

use App\Enums\Admin\AdminPermission;
use App\Models\ISO;
use App\Models\User;
use Illuminate\Support\Facades\Storage;

/** The start of an ISO 9660 disc: its volume descriptor is in the 17th sector. */
function fakeDisc(int $bytes = 40_000): string
{
    return str_pad(str_repeat("\0", 32769).'CD001', $bytes, 'a');
}

function sendIsoChunk(string $uuid, string $chunk, int $offset)
{
    return test()->call('PUT', "/api/admin/isos/uploads/{$uuid}", [], [], [], [
        'HTTP_UPLOAD_OFFSET' => (string) $offset,
        'CONTENT_LENGTH' => (string) strlen($chunk),
        'HTTP_ACCEPT' => 'application/json',
    ], $chunk);
}

beforeEach(function (): void {
    Storage::fake('local');
    $this->artifacts = Storage::fake('artifacts');
    $this->actingAs(operator([AdminPermission::ISOS_MANAGE]));
    $this->open = fn (string $name, string $body) => $this->postJson('/api/admin/isos/uploads', [
        'file_name' => $name, 'size' => strlen($body),
    ]);
});

it('takes an ISO in chunks and adds it to the library', function (): void {
    $body = fakeDisc();
    $uuid = ($this->open)('alpine.iso', $body)->assertCreated()->json('data.uuid');

    sendIsoChunk($uuid, substr($body, 0, 35_000), 0)->assertOk()->assertJsonPath('data.offset', 35_000);
    sendIsoChunk($uuid, substr($body, 35_000), 35_000)->assertOk();

    $file = $this->postJson("/api/admin/isos/uploads/{$uuid}/finalize")->assertOk()->json('data');

    expect($file)->toBe([
        'path' => ISO::uploadPath(hash('sha256', $body)),
        'sha256' => hash('sha256', $body),
        'size' => 40_000,
        'file_name' => 'alpine.iso',
    ])->and($this->artifacts->get($file['path']))->toBe($body);

    $this->postJson('/api/admin/isos', [
        'name' => 'Alpine', 'is_admin_only' => false, 'file_name' => 'alpine.iso', 'url' => null,
        'path' => $file['path'], 'sha256' => $file['sha256'], 'size' => $file['size'],
    ])->assertCreated();
});

it('refuses a file that is not an ISO with its first chunk', function (): void {
    $body = str_repeat('a', 40_000);

    ($this->open)('notes.txt', $body)->assertUnprocessable();
    $uuid = ($this->open)('notes.iso', $body)->json('data.uuid');

    sendIsoChunk($uuid, $body, 0)
        ->assertUnprocessable()
        ->assertJsonPath('message', 'This file isn’t an ISO image.');
    $this->getJson("/api/admin/isos/uploads/{$uuid}")->assertNotFound();
});

it('refuses one that is too short to be an ISO when it is finished', function (): void {
    $uuid = ($this->open)('short.iso', 'abc')->json('data.uuid');
    sendIsoChunk($uuid, 'abc', 0)->assertOk();

    $this->postJson("/api/admin/isos/uploads/{$uuid}/finalize")->assertUnprocessable();
});

it('keeps ISO and disk image uploads apart', function (): void {
    $this->actingAs(User::factory()->create(['is_root_admin' => true]));
    $iso = ($this->open)('alpine.iso', fakeDisc())->json('data.uuid');
    $image = $this->postJson('/api/admin/images/uploads', ['file_name' => 'disk.qcow2', 'size' => 10])->json('data.uuid');

    $this->getJson("/api/admin/images/uploads/{$iso}")->assertNotFound();
    $this->getJson("/api/admin/isos/uploads/{$image}")->assertNotFound();
});
