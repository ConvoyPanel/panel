<?php

use App\Enums\Admin\AdminPermission;
use App\Enums\Api\ApiKeyType;
use App\Models\Node;
use App\Models\User;
use App\Services\Admin\UpdateCheckService;
use App\Services\Anchor\AnchorReleaseService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/*
 * The dashboard's update notices. Each admin dismisses them for themselves,
 * and a newer version shows one again.
 */

beforeEach(function (): void {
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
    // The releases are kept for one request, and a test makes several.
    app()->forgetScopedInstances();
}

/** @return Collection<int, array<string, mixed>> the notices an admin sees */
function noticesFor(User $user): Collection
{
    return collect(test()->actingAs($user->fresh())->getJson('/api/admin/overview/update-notices')->assertOk()->json('data'));
}

/** @return list<string> such as `proxmox 9.2.10` */
function noticeNames(User $user): array
{
    return noticesFor($user)->map(fn (array $notice) => "{$notice['kind']} {$notice['version']}")->all();
}

/** @param  list<int>  $nodes */
function dismissNotice(User $user, string $kind, string $version, array $nodes = []): void
{
    test()->actingAs($user->fresh())
        ->postJson('/api/admin/overview/update-notices/dismiss', compact('kind', 'version', 'nodes'))
        ->assertNoContent();
}

/** Sends back what the admin was shown, as the dashboard does. */
function dismissAll(User $user): void
{
    noticesFor($user)->each(fn (array $notice) => dismissNotice($user, $notice['kind'], $notice['version'], array_column($notice['nodes'], 'id')));
}

it('names what has an update and the nodes it is for', function (): void {
    [$anchor, $proxmox, $panel] = noticesFor($this->admin)->all();

    // One for Anchor, about the nodes that need it for security.
    expect($anchor)->kind->toBe('anchor')->version->toBe('0.1.0-alpha.6')->is_security_update->toBeTrue()
        ->and(array_column($anchor['nodes'], 'display_name'))->toBe(['eu-central-1'])
        ->and($anchor['nodes'][0]['version'])->toBe('0.1.0-alpha.3')
        // The highest of the versions the nodes are offered, compared as versions.
        ->and($proxmox)->kind->toBe('proxmox')->version->toBe('9.2.10')->is_security_update->toBeFalse()
        // A kernel update is only marked in the nodes list.
        ->and(array_column($proxmox['nodes'], 'display_name'))->toBe(['eu-central-1', 'us-east-2'])
        ->and($panel)->kind->toBe('panel')->version->toBe('6.0.0-alpha.9')->current_version->toBe('6.0.0-alpha.8')->nodes->toBe([]);
});

it('is no security update once no node needs it for that', function (): void {
    Node::query()->where('agent_version', '0.1.0-alpha.3')->update(['agent_version' => '0.1.0-alpha.4']);

    $anchor = noticesFor($this->admin)->firstWhere('kind', 'anchor');

    expect($anchor['is_security_update'])->toBeFalse()
        ->and(array_column($anchor['nodes'], 'display_name'))->toBe(['eu-central-1', 'us-east-2']);
});

it('has none when everything is current', function (): void {
    Node::query()->update(['agent_version' => '0.1.0-alpha.6', 'pve_update_version' => null]);
    config()->set('app.version', '6.0.0-alpha.9');

    expect(noticeNames($this->admin))->toBe([]);
});

it('hides a dismissed notice from that admin only', function (): void {
    $other = User::factory()->create(['is_root_admin' => true]);

    dismissNotice($this->admin, 'proxmox', '9.2.10');

    expect(noticeNames($this->admin))->toBe(['anchor 0.1.0-alpha.6', 'panel 6.0.0-alpha.9'])
        ->and(noticeNames($other))->toBe(['anchor 0.1.0-alpha.6', 'proxmox 9.2.10', 'panel 6.0.0-alpha.9']);
});

it('shows it again when a newer version is out', function (): void {
    dismissAll($this->admin);
    expect(noticeNames($this->admin))->toBe([]);

    releasesAre(panel: '6.0.0-alpha.10', anchor: '0.1.0-alpha.10');

    expect(noticeNames($this->admin))->toBe(['anchor 0.1.0-alpha.10', 'panel 6.0.0-alpha.10']);
});

it('has a notice for each major version of Proxmox VE', function (): void {
    dismissAll($this->admin);

    Node::factory()->create(['agent_version' => '0.1.0-alpha.6', 'pve_version' => '8.4.1', 'pve_update_version' => '8.4.21']);

    expect(noticeNames($this->admin))->toBe(['proxmox 8.4.21']);
});

it('shows a security update again when another node needs it', function (): void {
    dismissAll($this->admin);

    Node::factory()->create(['display_name' => 'us-south-1', 'agent_version' => '0.1.0-alpha.5']);
    expect(noticeNames($this->admin))->toBe([]);

    Node::factory()->create(['display_name' => 'ap-south-1', 'agent_version' => '0.1.0-alpha.2']);
    expect(noticeNames($this->admin))->toBe(['anchor 0.1.0-alpha.6']);
});

it('keeps the newer of two dismissed versions', function (): void {
    dismissNotice($this->admin, 'proxmox', '9.2.10');
    // From a tab that was open since before.
    dismissNotice($this->admin, 'proxmox', '9.2.4');

    expect(noticeNames($this->admin))->not->toContain('proxmox 9.2.10');
});

it('leaves out what the admin can\'t open', function (): void {
    expect(noticeNames(operator([AdminPermission::OVERVIEW_READ])))->toBe([])
        ->and(noticeNames(operator([AdminPermission::OVERVIEW_READ, AdminPermission::NODES_READ])))
        ->toBe(['anchor 0.1.0-alpha.6', 'proxmox 9.2.10']);
});

it('refuses a notice or a version that is not one', function (array $body, string $field): void {
    $this->actingAs($this->admin)
        ->postJson('/api/admin/overview/update-notices/dismiss', $body)
        ->assertUnprocessable()
        ->assertJsonValidationErrors([$field]);
})->with([
    'kind' => [['kind' => 'failed_backups', 'version' => '1.0.0'], 'kind'],
    'version' => [['kind' => 'anchor', 'version' => 'latest'], 'version'],
]);

it('is not for customers or API tokens', function (): void {
    $this->actingAs(User::factory()->create())
        ->getJson('/api/admin/overview/update-notices')
        ->assertForbidden();

    $token = $this->admin->createToken('test', ApiKeyType::APPLICATION)->plainTextToken;
    $this->app['auth']->forgetGuards();

    $this->withToken($token)
        ->getJson('/api/application/v1/overview/update-notices')
        ->assertForbidden();
});
