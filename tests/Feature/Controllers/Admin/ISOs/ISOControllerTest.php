<?php

use App\Enums\Admin\AdminPermission;
use App\Enums\Audit\AuditEvent;
use App\Models\AuditLog;
use App\Models\ISO;
use App\Models\Node;
use App\Models\Storage;
use App\Models\User;
use App\Services\Images\ImageSourceResolver;
use App\Support\Outbound\RedirectFollower;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage as Filesystem;

beforeEach(function (): void {
    $this->user = User::factory()->create(['is_root_admin' => true]);
    $this->node = Node::factory()->create();
    $this->storage = Storage::factory()->create(['pve_content' => 'images,iso']);
    $this->node->storages()->attach($this->storage);
});

it('lists the library without naming a node', function (): void {
    ISO::factory()->count(3)->create();

    $this->actingAs($this->user)
        ->getJson('/api/admin/isos')
        ->assertOk()
        ->assertJsonCount(3, 'data');
});

it('adds an ISO from a URL, without downloading anything', function (): void {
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
        ->assertJsonPath('data.is_hosted', false);

    expect(ISO::where('file_name', 'debian-12.iso')->exists())->toBeTrue();
});

it('refuses an ISO with neither a URL nor an uploaded file', function (): void {
    $this->actingAs($this->user)
        ->postJson('/api/admin/isos', [
            'name' => 'Nowhere',
            'file_name' => 'nowhere.iso',
            'is_admin_only' => false,
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['url', 'path']);
});

it('refuses an ISO claiming both a URL and an upload', function (): void {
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

it("won't reuse a file name another ISO already answers to", function (): void {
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

it('renames an ISO', function (): void {
    $iso = ISO::factory()->create();

    $this->actingAs($this->user)
        ->putJson("/api/admin/isos/{$iso->uuid}", ['name' => 'Updated ISO'])
        ->assertOk()
        ->assertJsonPath('data.name', 'Updated ISO');
});

it('changes the file name, URL and checksum of a linked ISO', function (): void {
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
        ->assertJsonPath('data.file_name', 'os-2.iso');

    expect(AuditLog::query()->forEvent(AuditEvent::ADMIN_ISO_UPDATED)->latest('id')->first()->properties['changed'])
        ->toContain('file_name', 'sha256');
});

it('refuses a URL on an uploaded ISO, and a file name another ISO has', function (): void {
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

it('deletes an ISO without touching any node', function (): void {
    // Copies already on nodes are left where they are: reaching into every
    // node to reclaim cache space is a sweep that half-completes.
    Http::preventStrayRequests();

    $iso = ISO::factory()->create();

    $this->actingAs($this->user)
        ->deleteJson("/api/admin/isos/{$iso->uuid}")
        ->assertNoContent();

    expect(ISO::find($iso->id))->toBeNull();
});

it('inspects a link through whichever node can answer', function (): void {
    Http::fake([
        '*/query-url-metadata*' => Http::response(
            file_get_contents(
                base_path('tests/Fixtures/Repositories/Node/Storage/QueryIsoData.json'),
            ),
            200,
        ),
    ]);

    $this->actingAs($this->user)
        ->postJson('/api/admin/isos/query-remote-file', ['url' => 'https://example.invalid/virtio-win.iso'])
        ->assertOk();
});

it('asks another node about a link when the first is down', function (): void {
    $other = Node::factory()->create(['name' => 'second']);
    $other->storages()->attach(Storage::factory()->create(['pve_content' => 'iso']));
    $isDown = true;
    Http::fake(function (Request $request) use (&$isDown, $other) {
        if ($isDown || ! str_contains($request->url(), "/nodes/{$other->name}/")) {
            throw new ConnectionException('No route to host');
        }

        return Http::response(['data' => ['filename' => 'os.iso', 'mimetype' => 'application/octet-stream', 'size' => 5]]);
    });
    $ask = fn () => $this->actingAs($this->user)
        ->postJson('/api/admin/isos/query-remote-file', ['url' => 'https://example.invalid/os.iso']);

    // A 500 before: the form said nothing and the ISO couldn't be added.
    $ask()->assertUnprocessable()->assertJsonPath('code', 'invalid_iso_link');
    $isDown = false;
    $ask()->assertOk()->assertJsonPath('data.file_name', 'os.iso');
});

it('adds a link nobody could check, whose size is unknown', function (): void {
    $this->actingAs($this->user)
        ->postJson('/api/admin/isos', [
            'name' => 'OS', 'file_name' => 'os.iso', 'url' => 'https://example.invalid/os.iso',
            'path' => null, 'sha256' => null, 'size' => null, 'is_admin_only' => false,
        ])
        ->assertCreated();
});

it('says so when no node can inspect a link', function (): void {
    Storage::query()->update(['pve_content' => 'images']);

    $this->actingAs($this->user)
        ->postJson('/api/admin/isos/query-remote-file', ['url' => 'https://example.invalid/virtio-win.iso'])
        ->assertStatus(409);
});

it('records only the fields an ISO update changed', function (): void {
    $iso = ISO::factory()->create(['name' => 'Before']);

    $this->travel(5)->seconds();

    $this->actingAs($this->user)
        ->putJson("/api/admin/isos/{$iso->uuid}", ['name' => 'After'])
        ->assertOk();

    expect(AuditLog::query()->forEvent(AuditEvent::ADMIN_ISO_UPDATED)->sole()->properties['changed'])
        ->toBe(['name']);
});

it('reads a link that answers without a size or type', function (): void {
    Http::fake(['*/query-url-metadata*' => Http::response(['data' => ['filename' => 'os.iso']])]);

    $this->actingAs($this->user)
        ->postJson('/api/admin/isos/query-remote-file', ['url' => 'https://example.invalid/os.iso'])
        ->assertOk()
        ->assertJsonPath('data.file_name', 'os.iso')
        ->assertJsonPath('data.size', null);
});

it('has a node look at what a link ends at, unless that is private', function (): void {
    Http::fake([
        'example.invalid/latest' => Http::response(status: 302, headers: ['Location' => '/debian-13.iso']),
        'example.invalid/inside' => Http::response(status: 302, headers: ['Location' => 'http://127.0.0.1:8006/']),
        'example.invalid/*' => Http::response('the file'),
        '*/query-url-metadata*' => Http::response(['data' => ['size' => 5]]),
    ]);
    app()->forgetInstance(RedirectFollower::class);
    $ask = fn (string $link) => $this->actingAs($this->user)->postJson('/api/admin/isos/query-remote-file', ['url' => $link]);

    $ask('https://example.invalid/latest')->assertOk()->assertJsonPath('data.file_name', 'debian-13.iso');
    $ask('https://example.invalid/inside')->assertUnprocessable()->assertJsonValidationErrorFor('url');

    Http::assertSent(fn (Request $request) => str_contains(urldecode($request->url()), 'url=https://example.invalid/debian-13.iso'));
    expect(Http::recorded(fn (Request $request) => str_contains($request->url(), 'query-url-metadata')))->toHaveCount(1);
});

it('needs isos.manage to have a node fetch a link', function (): void {
    Http::preventStrayRequests();

    $this->actingAs(operator([AdminPermission::ISOS_READ]))
        ->postJson('/api/admin/isos/query-remote-file', ['url' => 'https://example.invalid/os.iso'])
        ->assertForbidden();
});

it('refuses a link to a private address', function (): void {
    Http::preventStrayRequests();
    fakeDns(['mirror.internal' => ['10.0.0.5']]);
    $iso = ISO::factory()->create();
    $this->actingAs($this->user);

    foreach (['http://127.0.0.1:8006/os.iso', 'http://mirror.internal/os.iso'] as $link) {
        $this->postJson('/api/admin/isos/query-remote-file', ['url' => $link])
            ->assertJsonValidationErrorFor('url');
        $this->postJson('/api/admin/isos', [
            'name' => 'OS', 'file_name' => 'os.iso', 'url' => $link, 'is_admin_only' => false,
        ])->assertJsonValidationErrorFor('url');
        $this->putJson("/api/admin/isos/{$iso->uuid}", ['name' => 'OS', 'url' => $link])
            ->assertJsonValidationErrorFor('url');
    }
});

it('keeps a private URL an ISO already has when it is edited', function (): void {
    $iso = ISO::factory()->create(['url' => 'http://10.0.0.5/os.iso']);

    $this->actingAs($this->user)
        ->putJson("/api/admin/isos/{$iso->uuid}", ['name' => 'Renamed', 'url' => $iso->url])
        ->assertOk();
});

it('refuses a file name that is not text', function (): void {
    $this->actingAs($this->user)
        ->postJson('/api/admin/isos', [
            'name' => 'OS', 'file_name' => ['a.iso'], 'url' => 'https://example.invalid/os.iso', 'is_admin_only' => false,
        ])
        ->assertJsonValidationErrorFor('file_name');
});

describe('uploaded files', function (): void {
    beforeEach(function (): void {
        $this->disk = Filesystem::fake(app(ImageSourceResolver::class)->diskName());
        $this->path = ISO::uploadPath(str_repeat('a', 64));
        $this->disk->put($this->path, 'iso');
        $this->disk->put('image-1.qcow2', 'image');
        $this->actingAs($this->user);
    });

    it('takes only a path the upload answered with', function (): void {
        $add = fn (string $path) => $this->postJson('/api/admin/isos', [
            'name' => 'OS', 'file_name' => 'os.iso', 'path' => $path, 'is_admin_only' => false,
        ]);

        $add('image-1.qcow2')->assertJsonValidationErrorFor('path');
        $add('../image-1.qcow2')->assertJsonValidationErrorFor('path');
        $add(ISO::uploadPath(str_repeat('b', 64)))->assertJsonValidationErrorFor('path');
        $add($this->path)->assertCreated();
    });

    it('deletes the file with the last ISO that uses it', function (): void {
        [$first, $second] = ISO::factory()->count(2)->create(['url' => null, 'path' => $this->path]);

        $this->deleteJson("/api/admin/isos/{$first->uuid}")->assertNoContent();
        $this->disk->assertExists($this->path);

        $this->deleteJson("/api/admin/isos/{$second->uuid}")->assertNoContent();
        $this->disk->assertMissing($this->path);
    });

    it('leaves a file that is not an uploaded ISO', function (): void {
        $iso = ISO::factory()->create(['url' => null, 'path' => 'image-1.qcow2']);

        $this->deleteJson("/api/admin/isos/{$iso->uuid}")->assertNoContent();
        $this->disk->assertExists('image-1.qcow2');
    });
});
