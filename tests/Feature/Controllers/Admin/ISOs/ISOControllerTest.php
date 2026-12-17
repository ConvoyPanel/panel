<?php

use App\Enums\Audit\AuditEvent;
use App\Models\AuditLog;
use App\Models\ISO;
use App\Models\Node;
use App\Models\Storage;
use App\Models\User;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $this->user = User::factory()->create(['is_root_admin' => true]);
    $this->node = Node::factory()->create();
    $this->storage = Storage::factory()->create(['pve_content' => 'images,iso']);
    $this->node->storages()->attach($this->storage);
});

it('lists the library without naming a node', function () {
    ISO::factory()->count(3)->create();

    $this->actingAs($this->user)
        ->getJson('/api/admin/isos')
        ->assertOk()
        ->assertJsonCount(3, 'items');
});

it('adds an ISO from a URL, without downloading anything', function () {
    // Adding is a panel-level act now: no node is chosen, nothing is
    // transferred, and no download job is queued. The first node to mount it
    // is the one that fetches it.
    $this->actingAs($this->user)
        ->postJson('/api/admin/isos', [
            'name' => 'Debian 12',
            'file_name' => 'debian-12.iso',
            'url' => 'https://example.invalid/debian-12.iso',
            'sha256' => str_repeat('a', 64),
            'is_admin_only' => false,
        ])
        ->assertCreated()
        ->assertJsonPath('data.isHosted', false);

    expect(ISO::where('file_name', 'debian-12.iso')->exists())->toBeTrue();
});

it('refuses an ISO with neither a URL nor an uploaded file', function () {
    $this->actingAs($this->user)
        ->postJson('/api/admin/isos', [
            'name' => 'Nowhere',
            'file_name' => 'nowhere.iso',
            'is_admin_only' => false,
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['url', 'path']);
});

it('refuses an ISO claiming both a URL and an upload', function () {
    // Both answer the same question, so accepting both would only leave a
    // question about which one a node was handed.
    $this->actingAs($this->user)
        ->postJson('/api/admin/isos', [
            'name' => 'Both',
            'file_name' => 'both.iso',
            'url' => 'https://example.invalid/both.iso',
            'path' => 'iso-'.str_repeat('b', 64).'.iso',
            'is_admin_only' => false,
        ])
        ->assertStatus(422);
});

it("won't reuse a file name another ISO already answers to", function () {
    ISO::factory()->create(['file_name' => 'duplicate.iso']);

    $this->actingAs($this->user)
        ->postJson('/api/admin/isos', [
            'name' => 'Test ISO',
            'file_name' => 'duplicate.iso',
            'url' => 'https://example.invalid/duplicate.iso',
            'is_admin_only' => false,
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors('file_name');
});

it('renames an ISO', function () {
    $iso = ISO::factory()->create();

    $this->actingAs($this->user)
        ->putJson("/api/admin/isos/{$iso->uuid}", ['name' => 'Updated ISO'])
        ->assertOk()
        ->assertJsonPath('data.name', 'Updated ISO');
});

it('changes the file name, URL and checksum of a linked ISO', function () {
    $iso = ISO::factory()->create([
        'file_name' => 'original.iso',
        'url' => 'https://old-mirror.example.com/os.iso',
        'path' => null,
        'sha256' => null,
    ]);
    $hash = str_repeat('ab', 32);

    // A new mirror and a first checksum describe the same file, so the name can stay.
    $this->actingAs($this->user)
        ->putJson("/api/admin/isos/{$iso->uuid}", [
            'name' => $iso->name,
            'url' => 'https://new-mirror.example.com/os.iso',
            'sha256' => strtoupper($hash),
        ])
        ->assertOk()
        ->assertJsonPath('data.url', 'https://new-mirror.example.com/os.iso')
        ->assertJsonPath('data.sha256', $hash);

    // A different checksum is a different file: nodes would keep the old copy under this name.
    $this->actingAs($this->user)
        ->putJson("/api/admin/isos/{$iso->uuid}", ['name' => $iso->name, 'sha256' => str_repeat('cd', 32)])
        ->assertJsonValidationErrors(['file_name' => 'A new checksum is a new file. Give it a new file name so nodes fetch it again.']);

    $this->actingAs($this->user)
        ->putJson("/api/admin/isos/{$iso->uuid}", [
            'name' => $iso->name,
            'sha256' => str_repeat('cd', 32),
            'file_name' => 'os-2.iso',
        ])
        ->assertOk()
        ->assertJsonPath('data.fileName', 'os-2.iso');

    expect(AuditLog::query()->forEvent(AuditEvent::ADMIN_ISO_UPDATED)->latest('id')->first()->properties['changed'])
        ->toContain('file_name', 'sha256');
});

it('refuses a URL on an uploaded ISO, and a file name another ISO has', function () {
    $taken = ISO::factory()->create(['file_name' => 'taken.iso']);
    $iso = ISO::factory()->create(['url' => null, 'path' => 'isos/uploaded.iso']);

    $this->actingAs($this->user)
        ->putJson("/api/admin/isos/{$iso->uuid}", [
            'name' => $iso->name,
            'url' => 'https://example.com/os.iso',
            'file_name' => $taken->file_name,
        ])
        ->assertJsonValidationErrors(['url', 'file_name']);
});

it('deletes an ISO without touching any node', function () {
    // Copies already on nodes are left where they are: reaching into every
    // node to reclaim cache space is a sweep that half-completes.
    Http::preventStrayRequests();

    $iso = ISO::factory()->create();

    $this->actingAs($this->user)
        ->deleteJson("/api/admin/isos/{$iso->uuid}")
        ->assertNoContent();

    expect(ISO::find($iso->id))->toBeNull();
});

it('inspects a link through whichever node can answer', function () {
    Http::fake([
        '*/query-url-metadata*' => Http::response(
            file_get_contents(
                base_path('tests/Fixtures/Repositories/Node/Storage/QueryIsoData.json'),
            ),
            200,
        ),
    ]);

    $this->actingAs($this->user)
        ->getJson('/api/admin/isos/query-remote-file?link='.urlencode(
            'https://example.invalid/virtio-win.iso',
        ))
        ->assertOk();
});

it('says so when no node can inspect a link', function () {
    Storage::query()->update(['pve_content' => 'images']);

    $this->actingAs($this->user)
        ->getJson('/api/admin/isos/query-remote-file?link='.urlencode(
            'https://example.invalid/virtio-win.iso',
        ))
        ->assertStatus(409);
});

it('records only the fields an ISO update changed', function () {
    $iso = ISO::factory()->create(['name' => 'Before']);

    $this->travel(5)->seconds();

    $this->actingAs($this->user)
        ->putJson("/api/admin/isos/{$iso->uuid}", ['name' => 'After'])
        ->assertOk();

    expect(AuditLog::query()->forEvent(AuditEvent::ADMIN_ISO_UPDATED)->sole()->properties['changed'])
        ->toBe(['name']);
});
