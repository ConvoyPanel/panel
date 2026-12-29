<?php

use App\Enums\UpdateStatus;
use App\Services\Admin\UpdateCheckService;
use App\Services\Anchor\AnchorReleaseService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    Cache::flush();
});

/** @return array<string, mixed> */
function githubRelease(string $tag, array $overrides = []): array
{
    return [
        'tag_name' => $tag,
        'html_url' => "https://github.com/ConvoyPanel/panel/releases/tag/{$tag}",
        'published_at' => '2026-08-01T12:00:00Z',
        'draft' => false,
        'prerelease' => false,
        ...$overrides,
    ];
}

function fakeReleases(array ...$releases): void
{
    Http::fake(['api.github.com/*' => Http::response($releases ?: [githubRelease('v4.7.0')])]);
}

it('reports an update when the latest release is newer than the running version', function (): void {
    config()->set('app.version', '4.6.1');
    fakeReleases();

    $this->artisan('updates:check')->assertSuccessful();

    $status = app(UpdateCheckService::class)->status();

    expect($status->status)->toBe(UpdateStatus::UPDATE_AVAILABLE)
        ->and($status->updateAvailable)->toBeTrue()
        // The `v` prefix is a tagging convention, not part of the version the
        // panel embeds — both sides are compared without it.
        ->and($status->latestVersion)->toBe('4.7.0')
        ->and($status->currentVersion)->toBe('4.6.1')
        ->and($status->releaseUrl)->toBe('https://github.com/ConvoyPanel/panel/releases/tag/v4.7.0');
});

it('reports up to date when the running version matches the latest release', function (): void {
    config()->set('app.version', '4.7.0');
    fakeReleases();

    $this->artisan('updates:check')->assertSuccessful();

    $status = app(UpdateCheckService::class)->status();

    expect($status->status)->toBe(UpdateStatus::UP_TO_DATE)
        ->and($status->updateAvailable)->toBeFalse();
});

it('offers the stable release to a panel running a release candidate', function (): void {
    config()->set('app.version', '4.7.0-rc.1');
    fakeReleases();

    $status = app(UpdateCheckService::class)->check();

    expect($status->status)->toBe(UpdateStatus::UPDATE_AVAILABLE);
});

it('cannot compare a source checkout, but still records the latest release', function (): void {
    // `canary` is what a git tree reports; only the release workflow rewrites it.
    config()->set('app.version', 'canary');
    fakeReleases();

    $this->artisan('updates:check')->assertSuccessful();

    $status = app(UpdateCheckService::class)->status();

    expect($status->status)->toBe(UpdateStatus::UNKNOWN)
        ->and($status->updateAvailable)->toBeFalse()
        ->and($status->latestVersion)->toBe('4.7.0');
});

it('keeps the last known release when a check fails', function (): void {
    config()->set('app.version', '4.6.1');

    // A sequence, not two `Http::fake()` calls: stubs accumulate and the first
    // match wins, so a second fake for the same URL would never be reached.
    Http::fake(['api.github.com/repos/ConvoyPanel/anchor/*' => Http::response([githubRelease('v0.1.0')])]);
    Http::fakeSequence('api.github.com/repos/ConvoyPanel/panel/*')
        ->push([githubRelease('v4.7.0')])
        ->pushStatus(503);

    $this->artisan('updates:check')->assertSuccessful();
    $this->artisan('updates:check')->assertFailed();

    // A GitHub outage must not make an out-of-date panel look current.
    $status = app(UpdateCheckService::class)->status();

    expect($status->status)->toBe(UpdateStatus::UPDATE_AVAILABLE)
        ->and($status->latestVersion)->toBe('4.7.0');
});

it('reports unknown before any check has completed', function (): void {
    config()->set('app.version', '4.6.1');

    $status = app(UpdateCheckService::class)->status();

    expect($status->status)->toBe(UpdateStatus::UNKNOWN)
        ->and($status->latestVersion)->toBeNull()
        ->and($status->checkedAt)->toBeNull();
});

it('names the repository it watches', function (): void {
    $status = app(UpdateCheckService::class)->status();

    expect($status->repository)->toBe(config('convoy.updates.repository'));
});

it('checks the repository named in configuration', function (): void {
    config()->set('convoy.updates.repository', 'ExampleFork/panel');
    fakeReleases();

    $this->artisan('updates:check')->assertSuccessful();

    Http::assertSent(fn ($request) => $request->url() === 'https://api.github.com/repos/ExampleFork/panel/releases?per_page=100');
});

it('offers a prerelease panel the newest release of any kind', function (): void {
    config()->set('app.version', '6.0.0-alpha.7');
    fakeReleases(
        // Published after the prereleases, for the older major version.
        githubRelease('v5.0.3'),
        githubRelease('v6.0.0-alpha.10', ['prerelease' => true]),
        githubRelease('v6.0.0-alpha.9', ['prerelease' => true]),
        githubRelease('v6.0.0-alpha.11', ['prerelease' => true, 'draft' => true]),
    );

    $status = app(UpdateCheckService::class)->check();

    expect($status->status)->toBe(UpdateStatus::UPDATE_AVAILABLE)
        ->and($status->latestVersion)->toBe('6.0.0-alpha.10');
});

it('does not call an older stable release the latest on a prerelease panel', function (): void {
    config()->set('app.version', '6.0.0-alpha.7');
    fakeReleases(githubRelease('v5.0.2'));

    $status = app(UpdateCheckService::class)->check();

    expect($status->status)->toBe(UpdateStatus::UP_TO_DATE)
        ->and($status->latestVersion)->toBeNull()
        ->and($status->releaseUrl)->toBeNull()
        ->and($status->checkedAt)->not->toBeNull();
});

it('keeps prereleases from a stable panel', function (): void {
    config()->set('app.version', '5.0.2');
    fakeReleases(
        githubRelease('v6.0.0-alpha.7', ['prerelease' => true]),
        githubRelease('v6.0.0-beta.1'),
        githubRelease('v5.0.2'),
        githubRelease('v4.9.9'),
    );

    $status = app(UpdateCheckService::class)->check();

    expect($status->status)->toBe(UpdateStatus::UP_TO_DATE)
        ->and($status->latestVersion)->toBe('5.0.2');
});

it('fails the check when nothing can be compared', function (): void {
    config()->set('app.version', '5.0.2');
    fakeReleases(githubRelease('v6.0.0-alpha.7', ['prerelease' => true]));

    $this->artisan('updates:check')->assertFailed();
});

it('checks Anchor even when the panel check fails', function (): void {
    config()->set('app.version', '6.0.0-alpha.7');
    Http::fake([
        'api.github.com/repos/ConvoyPanel/panel/*' => Http::response(status: 503),
        'api.github.com/repos/ConvoyPanel/anchor/*' => Http::response([
            githubRelease('v0.1.0-alpha.10', ['prerelease' => true]),
            githubRelease('v0.1.0-alpha.9', ['prerelease' => true]),
        ]),
    ]);

    $this->artisan('updates:check')->assertFailed();

    expect(app(AnchorReleaseService::class)->updateFor('0.1.0-alpha.9')?->version)->toBe('0.1.0-alpha.10');
});

it('fails when the Anchor releases cannot be read, and keeps the ones it had', function (): void {
    config()->set('app.version', '4.6.1');
    Http::fake(['api.github.com/repos/ConvoyPanel/panel/*' => Http::response([githubRelease('v4.7.0')])]);
    Http::fakeSequence('api.github.com/repos/ConvoyPanel/anchor/*')
        ->push([githubRelease('v1.2.0')])
        ->pushStatus(503);

    $this->artisan('updates:check')->assertSuccessful();
    $this->artisan('updates:check')->assertFailed();

    expect(app(AnchorReleaseService::class)->updateFor('1.1.0')?->version)->toBe('1.2.0');
});
