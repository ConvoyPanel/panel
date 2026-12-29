<?php

use App\Exceptions\Http\RefusedException;
use App\Models\ISO;
use App\Models\Node;
use App\Models\Storage;
use App\Services\ISOs\ISOResidencyService;
use Illuminate\Support\Facades\Http;

function isoStorageOn(Node $node): Storage
{
    $node->storages()->update(['pve_content' => 'images']);

    $storage = Storage::factory()->create(['name' => 'local', 'pve_content' => 'images,iso']);
    $node->storages()->attach($storage);

    return $storage;
}

/** PVE's ISO content listing, plus a stub for the download it may start. */
function fakeISOContent(array $volids, ?callable $onDownload = null, int $size = 700 * 1048576): void
{
    Http::fake([
        '*/storage/*/content*' => fn ($request) => Http::response([
            'data' => $request->method() === 'DELETE' ? null : array_map(fn (string $volid) => ['volid' => $volid, 'size' => $size], $volids),
        ]),
        '*/download-url' => function ($request) use ($onDownload) {
            $onDownload && $onDownload($request);

            return Http::response(['data' => 'UPID:download']);
        },
    ]);
}

it('fetches an ISO the node has never seen', function (): void {
    [, $node] = createServerModel();
    isoStorageOn($node);

    $sent = null;
    fakeISOContent([], function ($request) use (&$sent): void {
        $sent = $request->data();
    });

    $iso = ISO::factory()->create([
        'file_name' => 'debian-12.iso',
        'url' => 'https://example.invalid/debian-12.iso',
        'sha256' => str_repeat('c', 64),
    ]);

    expect(app(ISOResidencyService::class)->ensureResident($node, $iso))->not->toBeNull()
        ->and($sent['content'])->toBe('iso')
        ->and($sent['filename'])->toBe('debian-12.iso')
        // Proxmox verifies it, so the panel never has to trust the origin.
        ->and($sent['checksum'])->toBe(str_repeat('c', 64))
        ->and($sent['checksum-algorithm'])->toBe('sha256');
});

it('gives the node what the link ends at', function (): void {
    [, $node] = createServerModel();
    isoStorageOn($node);
    fakeRedirects(['https://example.invalid/latest' => 'https://cdn.example.invalid/debian-13.iso?signature=abc']);
    fakeISOContent([]);

    app(ISOResidencyService::class)->ensureResident($node, ISO::factory()->create(['url' => 'https://example.invalid/latest']));

    Http::assertSent(fn ($request) => ($request->data()['url'] ?? null) === 'https://cdn.example.invalid/debian-13.iso?signature=abc');
});

it('does nothing when the node already has the file', function (): void {
    [, $node] = createServerModel();
    $storage = isoStorageOn($node);

    fakeISOContent(["{$storage->name}:iso/debian-12.iso"]);

    $iso = ISO::factory()->create(['file_name' => 'debian-12.iso']);
    $service = app(ISOResidencyService::class);

    expect($service->isResident($node, $iso))->toBeTrue()
        ->and($service->ensureResident($node, $iso))->toBeNull();
});

it('leaves a file alone that may be somebody else\'s ISO', function (): void {
    [, $node] = createServerModel();
    isoStorageOn($node);
    fakeISOContent(['local:iso/debian-12.iso'], size: 60 * 1048576);

    expect(app(ISOResidencyService::class)->ensureResident(
        $node,
        ISO::factory()->create(['file_name' => 'debian-12.iso', 'size' => 700 * 1048576]),
    ))->toBeNull();
});

it('replaces a copy that is too small to be the ISO', function (int $size): void {
    // What a link that has expired leaves on a node: the page that says so, under the ISO's name.
    [, $node] = createServerModel();
    isoStorageOn($node);
    fakeISOContent(['local:iso/debian-12.iso'], size: $size);
    $iso = ISO::factory()->create(['file_name' => 'debian-12.iso', 'size' => 700 * 1048576]);
    $service = app(ISOResidencyService::class);

    expect($service->isResident($node, $iso))->toBeFalse()
        ->and($service->ensureResident($node, $iso))->toBe('UPID:download');

    Http::assertSentInOrder([
        fn () => true,
        fn () => true,
        fn () => true,
        fn ($request) => $request->method() === 'DELETE' && str_contains(urldecode($request->url()), 'local:iso/debian-12.iso'),
        fn ($request) => str_contains($request->url(), 'download-url'),
    ]);
})->with(['a web page' => 2048, 'a long one' => 300 * 1024]);

it('sends no checksum when the library has no hash', function (): void {
    // A hash is optional -- an operator may only have a link -- and sending an
    // empty one would make Proxmox reject a download that would have worked.
    [, $node] = createServerModel();
    isoStorageOn($node);

    $sent = null;
    fakeISOContent([], function ($request) use (&$sent): void {
        $sent = $request->data();
    });

    app(ISOResidencyService::class)->ensureResident(
        $node,
        ISO::factory()->create(['sha256' => null]),
    );

    expect($sent)->not->toHaveKey('checksum');
});

it('names the volume a mount will point at', function (): void {
    [, $node] = createServerModel();
    $storage = isoStorageOn($node);

    $iso = ISO::factory()->create(['file_name' => 'debian-12.iso']);

    expect(app(ISOResidencyService::class)->volume($node, $iso))
        ->toBe("{$storage->name}:iso/debian-12.iso");
});

it('refuses when the node has nowhere to put an ISO', function (): void {
    [, $node] = createServerModel();
    Storage::query()->update(['pve_content' => 'images']);

    expect(fn () => app(ISOResidencyService::class)->volume($node, ISO::factory()->create()))
        ->toThrow(RefusedException::class, 'accepts ISOs');
});
