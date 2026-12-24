<?php

use App\Enums\Api\ApiKeyType;
use App\Models\Node;
use App\Models\User;
use App\Services\Admin\UpdateCheckService;
use App\Services\Anchor\AnchorReleaseService;
use Illuminate\Support\Facades\Cache;

/*
 * The dashboard's update notices. Each admin dismisses them for themselves,
 * and a newer version shows one again.
 */

beforeEach(function () {
    Cache::flush();
    config()->set('app.version', '6.0.0-alpha.8');
    $this->admin = User::factory()->create(['is_root_admin' => true]);

    releasesAre(panel: '6.0.0-alpha.9', anchor: '0.1.0-alpha.6');
    Node::factory()->create(['display_name' => 'eu-central-1', 'agent_version' => '0.1.0-alpha.3', 'pve_version' => '9.1.6', 'pve_update_version' => '9.2.4']);
    Node::factory()->create(['display_name' => 'us-east-2', 'agent_version' => '0.1.0-alpha.5', 'pve_version' => '9.2.2', 'pve_update_version' => '9.2.10']);
    Node::factory()->create(['display_name' => 'us-west-1', 'agent_version' => '0.1.0-alpha.6', 'pve_version' => '9.2.10', 'pve_kernel_update_version' => '7.0.14-36']);
});

function releasesAre(string $panel, string $anchor): void
{
    Cache::put(UpdateCheckService::CACHE_KEY, [
        'version' => $panel, 'url' => null, 'releasedAt' => null, 'checkedAt' => now()->toIso8601String(),
    ]);
    Cache::put(AnchorReleaseService::CACHE_KEY, [
        ['version' => $anchor, 'url' => null, 'releasedAt' => null, 'prerelease' => true],
    ]);
}

/** @return array<string, array<string, mixed>> the notices an admin sees, by kind */
function noticesFor(User $user): array
{
    return collect(test()->actingAs($user->fresh())->getJson('/api/admin/overview/update-notices')->assertOk()->json('data'))
        ->keyBy('kind')
        ->all();
}

function dismissNotice(User $user, string $kind, string $version): void
{
    test()->actingAs($user->fresh())
        ->postJson('/api/admin/overview/update-notices/dismiss', compact('kind', 'version'))
        ->assertNoContent();
}

it('names what has an update and the nodes it is for', function () {
    $notices = noticesFor($this->admin);

    expect(array_keys($notices))->toBe(['anchor_security', 'anchor', 'proxmox', 'panel'])
        ->and(array_column($notices['anchor_security']['nodes'], 'displayName'))->toBe(['eu-central-1'])
        ->and($notices['anchor_security']['nodes'][0]['version'])->toBe('0.1.0-alpha.3')
        ->and($notices['anchor'])->version->toBe('0.1.0-alpha.6')
        ->and(array_column($notices['anchor']['nodes'], 'displayName'))->toBe(['eu-central-1', 'us-east-2'])
        // The highest of the versions the nodes are offered, compared as versions.
        ->and($notices['proxmox'])->version->toBe('9.2.10')
        // A kernel update is only marked in the nodes list.
        ->and(array_column($notices['proxmox']['nodes'], 'displayName'))->toBe(['eu-central-1', 'us-east-2'])
        ->and($notices['panel'])->version->toBe('6.0.0-alpha.9')->currentVersion->toBe('6.0.0-alpha.8')->nodes->toBe([]);
});

it('has none when everything is current', function () {
    Node::query()->update(['agent_version' => '0.1.0-alpha.6', 'pve_update_version' => null]);
    config()->set('app.version', '6.0.0-alpha.9');

    expect(noticesFor($this->admin))->toBe([]);
});

it('hides a dismissed notice from that admin only', function () {
    $other = User::factory()->create(['is_root_admin' => true]);

    dismissNotice($this->admin, 'anchor', '0.1.0-alpha.6');
    dismissNotice($this->admin, 'proxmox', '9.2.10');

    expect(array_keys(noticesFor($this->admin)))->toBe(['anchor_security', 'panel'])
        ->and(array_keys(noticesFor($other)))->toBe(['anchor_security', 'anchor', 'proxmox', 'panel']);
});

it('shows it again when a newer version is out', function () {
    dismissNotice($this->admin, 'anchor', '0.1.0-alpha.6');
    dismissNotice($this->admin, 'anchor_security', '0.1.0-alpha.6');
    dismissNotice($this->admin, 'panel', '6.0.0-alpha.9');

    releasesAre(panel: '6.0.0-alpha.10', anchor: '0.1.0-alpha.10');

    expect(array_keys(noticesFor($this->admin)))->toBe(['anchor_security', 'anchor', 'proxmox', 'panel']);
});

it('refuses a notice or a version that is not one', function (array $body, string $field) {
    $this->actingAs($this->admin)
        ->postJson('/api/admin/overview/update-notices/dismiss', $body)
        ->assertUnprocessable()
        ->assertJsonValidationErrors([$field]);
})->with([
    'kind' => [['kind' => 'failed_backups', 'version' => '1.0.0'], 'kind'],
    'version' => [['kind' => 'anchor', 'version' => 'latest'], 'version'],
]);

it('is not for customers or API tokens', function () {
    $this->actingAs(User::factory()->create())
        ->getJson('/api/admin/overview/update-notices')
        ->assertForbidden();

    $token = $this->admin->createToken('test', ApiKeyType::APPLICATION)->plainTextToken;
    $this->app['auth']->forgetGuards();

    $this->withToken($token)
        ->getJson('/api/application/overview/update-notices')
        ->assertForbidden();
});
