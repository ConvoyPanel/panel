<?php

use App\Models\User;
use App\Services\Anchor\AnchorReleaseService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    Cache::flush();
    config()->set('app.version', '4.6.1');
});

$release = fn () => Http::fake(['api.github.com/*' => Http::response([[
    'tag_name' => 'v4.7.0',
    'html_url' => 'https://github.com/ConvoyPanel/panel/releases/tag/v4.7.0',
    'published_at' => '2026-08-01T12:00:00Z',
]])]);

it('serves the last completed check without touching GitHub', function () use ($release): void {
    $admin = User::factory()->create(['is_root_admin' => true]);

    $release();
    $this->artisan('updates:check')->assertSuccessful();
    Http::fake();

    $this->actingAs($admin)->getJson('/api/admin/version')
        ->assertOk()
        ->assertJsonPath('data.current_version', '4.6.1')
        ->assertJsonPath('data.latest_version', '4.7.0')
        ->assertJsonPath('data.status', 'update_available')
        ->assertJsonPath('data.update_available', true)
        ->assertJsonPath('data.repository', 'ConvoyPanel/panel');

    // The read path must never block on a third party being reachable.
    Http::assertNothingSent();
});

it('reports an unknown status rather than failing before the first check', function (): void {
    $admin = User::factory()->create(['is_root_admin' => true]);

    $this->actingAs($admin)->getJson('/api/admin/version')
        ->assertOk()
        ->assertJsonPath('data.status', 'unknown')
        ->assertJsonPath('data.latest_version', null);
});

it('checks on demand', function () use ($release): void {
    $admin = User::factory()->create(['is_root_admin' => true]);
    $release();

    // 201 rather than 200 because that is what every POST returning a Data
    // object answers with in this app, not because anything was created.
    $this->actingAs($admin)->postJson('/api/admin/version/check')
        ->assertCreated()
        ->assertJsonPath('data.latest_version', '4.7.0');
});

it('checks for a newer Anchor as well', function (): void {
    Http::fake([
        'api.github.com/repos/ConvoyPanel/panel/*' => Http::response([['tag_name' => 'v4.7.0']]),
        'api.github.com/repos/ConvoyPanel/anchor/*' => Http::response([['tag_name' => 'v0.2.0']]),
    ]);

    $this->actingAs(User::factory()->create(['is_root_admin' => true]))->postJson('/api/admin/version/check')->assertCreated();

    expect(app(AnchorReleaseService::class)->updateFor('0.1.0')?->version)->toBe('0.2.0');
});

it('surfaces a failed on-demand check as unavailable', function (): void {
    $admin = User::factory()->create(['is_root_admin' => true]);
    Http::fake(['api.github.com/*' => Http::response(status: 403)]);

    $this->actingAs($admin)->postJson('/api/admin/version/check')
        ->assertStatus(503);
});

it('is not reachable by a non-admin', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)->getJson('/api/admin/version')
        ->assertForbidden();
});
