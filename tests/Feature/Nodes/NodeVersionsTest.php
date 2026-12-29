<?php

use App\Data\Node\Updates\PveUpdateData;
use App\Enums\Node\NodeStatus;
use App\Jobs\Node\PollNodeStatusJob;
use App\Jobs\Node\RefreshNodeVersionJob;
use App\Models\Node;
use App\Models\User;
use App\Services\Anchor\AnchorReleaseService;
use App\Services\Nodes\NodeStatusPollService;
use App\Services\Nodes\NodeVersionService;
use App\Services\Nodes\UnmanagedGuestService;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/*
 * The nodes list shows which Proxmox VE and Anchor each node runs and marks
 * the ones with an update. It reads only what the background checks recorded.
 */

beforeEach(function (): void {
    Cache::flush();
    $this->admin = User::factory()->create(['is_root_admin' => true]);
});

/** Caches Anchor releases, newest first, as `updates:check` does. */
function anchorReleases(string ...$versions): void
{
    Cache::put(AnchorReleaseService::CACHE_KEY, array_map(fn (string $version) => [
        'version' => $version,
        'url' => "https://github.com/ConvoyPanel/anchor/releases/tag/v{$version}",
        'releasedAt' => '2026-12-23T00:00:00Z',
        'prerelease' => str_contains($version, '-'),
    ], $versions));
}

function fakeNodeVersion(string $version, mixed $updates, mixed $installed = null, mixed $repositories = null, string $subscription = 'notfound'): void
{
    Http::fake([
        '*/nodes/*/version' => Http::response(['data' => ['version' => $version, 'release' => '9.2']]),
        '*/nodes/*/apt/update' => $updates,
        '*/nodes/*/apt/versions' => $installed ?? Http::response(['data' => []]),
        '*/nodes/*/apt/repositories' => $repositories ?? aptRepositories(['pve-no-subscription' => true]),
        '*/nodes/*/subscription' => Http::response(['data' => ['status' => $subscription]]),
    ]);
}

/** @param  array<string, bool>  $components  each in a file of its own, and whether it is enabled */
function aptRepositories(array $components): PromiseInterface
{
    return Http::response(['data' => ['files' => [
        ['path' => '/etc/apt/sources.list.d/debian.sources', 'repositories' => [
            ['Types' => ['deb'], 'URIs' => ['http://deb.debian.org/debian'], 'Suites' => ['trixie'], 'Components' => ['main'], 'Enabled' => 1],
            ['Types' => ['deb'], 'URIs' => ['http://example.com/flat'], 'Suites' => ['./'], 'Enabled' => 1],
        ]],
        ...collect($components)->map(fn (bool $enabled, string $component) => [
            'path' => "/etc/apt/sources.list.d/{$component}.sources",
            'repositories' => [['Types' => ['deb'], 'URIs' => ['http://download.proxmox.com/debian/pve'], 'Suites' => ['trixie'], 'Components' => [$component], 'Enabled' => (int) $enabled]],
        ])->values(),
    ]]]);
}

/** @param  array<string, string>  $packages  installed version by name */
function installedPackages(string $runningKernel, array $packages): PromiseInterface
{
    return Http::response(['data' => [
        ['Package' => 'proxmox-ve', 'OldVersion' => '9.2.0', 'Version' => '9.2.0', 'CurrentState' => 'Installed', 'RunningKernel' => $runningKernel],
        ['Package' => 'proxmox-kernel-9.9.9-1-pve-signed', 'Version' => '9.9.9-1', 'CurrentState' => 'NotInstalled'],
        ...collect($packages)->map(fn (string $version, string $name) => [
            'Package' => $name, 'OldVersion' => $version, 'Version' => '99', 'CurrentState' => 'Installed',
        ])->values(),
    ]]);
}

describe('recording a node', function (): void {
    it('keeps its Proxmox VE version and the update its repositories offer', function (): void {
        $node = Node::factory()->create();
        fakeNodeVersion('9.2.2', Http::response(['data' => [
            ['Package' => 'qemu-server', 'Version' => '9.1.4', 'OldVersion' => '9.1.2'],
            ['Package' => 'pve-manager', 'Version' => '9.2.4', 'OldVersion' => '9.2.2'],
        ]]));

        app(NodeVersionService::class)->refresh($node);

        expect($node->refresh())
            ->pve_version->toBe('9.2.2')
            ->pve_update_version->toBe('9.2.4')
            ->pve_updates_count->toBe(2);
    });

    it('keeps the kernel and QEMU they offer', function (array $packages, ?string $kernel, ?string $qemu): void {
        $node = Node::factory()->create();
        fakeNodeVersion('9.3.1', Http::response(['data' => array_map(
            fn (string $name, string $version) => ['Package' => $name, 'Version' => $version],
            array_keys($packages),
            $packages,
        )]));

        app(NodeVersionService::class)->refresh($node);

        expect($node->refresh())
            ->pve_update_version->toBeNull()
            ->pve_kernel_update_version->toBe($kernel)
            ->pve_qemu_update_version->toBe($qemu)
            ->pve_updates_count->toBe(count($packages));
    })->with([
        // What a 9.3.1 node answered on 2026-12-23.
        'a real node' => [[
            'vncterm' => '1.9.3',
            'proxmox-kernel-7.0' => '7.0.14-36',
            'proxmox-kernel-7.0.14-36-pve-signed' => '7.0.14-36',
            'lxc-pve' => '7.0.0-3',
            'proxmox-backup-file-restore' => '4.2.16-2',
            'qemu-server' => '9.2.26',
            'libpve-access-control' => '9.2.6',
            'pve-container' => '6.1.30',
            'proxmox-backup-client' => '4.2.16-2',
            'libpve-common-perl' => '9.2.16',
            'spiceterm' => '3.4.3',
        ], '7.0.14-36', null],
        'both' => [['pve-qemu-kvm' => '11.1.3-5', 'proxmox-kernel-7.0' => '7.0.14-36'], '7.0.14-36', '11.1.3-5'],
        'two kernel series' => [['proxmox-kernel-6.8' => '6.8.12-20', 'proxmox-kernel-6.17' => '6.17.9-1'], '6.17.9-1', null],
        'an older Proxmox VE' => [['pve-kernel-5.15' => '7.4-15'], '7.4-15', null],
        'packages that are neither' => [['proxmox-kernel-helper' => '9.2.4', 'pve-firmware' => '3.18-11'], null, null],
    ]);

    it('reports no update while only other packages have one', function (): void {
        $node = Node::factory()->create(['pve_version' => '9.2.4']);
        fakeNodeVersion('9.2.4', Http::response(['data' => [
            ['Package' => 'libc6', 'Version' => '2.41-13', 'OldVersion' => '2.41-12'],
        ]]));

        app(NodeVersionService::class)->refresh($node);

        expect($node->refresh())
            ->pve_update_version->toBeNull()
            ->pve_updates_count->toBe(1);
    });

    it('drops the update once the node runs a new version, even when it cannot list packages', function (): void {
        $node = Node::factory()->create([
            'pve_version' => '9.2.2', 'pve_update_version' => '9.2.4', 'pve_kernel_update_version' => '7.0.14-36',
            'pve_qemu_update_version' => '11.1.3-5', 'pve_updates_count' => 23,
        ]);
        fakeNodeVersion('9.2.4', Http::response(['data' => null], 403));

        app(NodeVersionService::class)->refresh($node);

        expect($node->refresh())
            ->pve_version->toBe('9.2.4')
            ->pve_update_version->toBeNull()
            ->pve_kernel_update_version->toBeNull()
            ->pve_qemu_update_version->toBeNull()
            ->pve_updates_count->toBeNull();
    });

    it('keeps what it knew when the node does not answer', function (): void {
        $node = Node::factory()->create(['pve_version' => '9.2.2', 'pve_update_version' => '9.2.4', 'pve_updates_count' => 23]);
        Http::fake(['*' => Http::failedConnection()]);

        app(NodeVersionService::class)->refresh($node);

        expect($node->refresh())
            ->pve_version->toBe('9.2.2')
            ->pve_update_version->toBe('9.2.4');
    });

    it('notices a kernel that is installed and not running', function (string $running, array $packages, ?string $current, ?string $pending): void {
        $this->freezeSecond();
        $node = Node::factory()->create();
        fakeNodeVersion('9.2.4', Http::response(['data' => []]), installedPackages($running, $packages));

        app(NodeVersionService::class)->refresh($node);

        expect($node->refresh())
            ->pve_kernel_version->toBe($current)
            ->pve_kernel_pending_version->toBe($pending)
            ->pve_qemu_version->toBe('11.1.3-4')
            ->pve_checked_at->toEqual(now());
    })->with([
        'after an update' => ['7.0.14-34-pve', [
            'pve-qemu-kvm' => '11.1.3-4',
            'proxmox-kernel-helper' => '9.2.4',
            'proxmox-kernel-7.0' => '7.0.14-36',
            'proxmox-kernel-7.0.14-9-pve-signed' => '7.0.14-9',
            'proxmox-kernel-7.0.14-36-pve-signed' => '7.0.14-36',
            'proxmox-kernel-7.0.14-34-pve-signed' => '7.0.14-34',
        ], '7.0.14-34', '7.0.14-36'],
        'after the restart' => ['7.0.14-36-pve', [
            'pve-qemu-kvm' => '11.1.3-4',
            'proxmox-kernel-7.0.14-36-pve-signed' => '7.0.14-36',
            'proxmox-kernel-7.0.14-34-pve-signed' => '7.0.14-34',
        ], '7.0.14-36', null],
        'on Proxmox VE 7' => ['5.15.107-2-pve', [
            'pve-qemu-kvm' => '11.1.3-4',
            'pve-kernel-5.15' => '7.4-15',
            'pve-kernel-5.15.158-2-pve' => '5.15.158-2',
        ], '5.15.107-2', '5.15.158-2'],
        'on a kernel of its own' => ['6.12.0-custom', [
            'pve-qemu-kvm' => '11.1.3-4',
            'proxmox-kernel-7.0.14-36-pve-signed' => '7.0.14-36',
        ], null, null],
    ]);

    it('notices a node that gets no Proxmox updates', function (array $components, string $subscription, bool $has): void {
        $node = Node::factory()->create();
        fakeNodeVersion('9.2.4', Http::response(['data' => []]), repositories: aptRepositories($components), subscription: $subscription);

        app(NodeVersionService::class)->refresh($node);

        expect($node->refresh()->pve_has_repository)->toBe($has)
            ->and(PveUpdateData::fromNode($node)?->hasRepository)->toBe($has ? null : false);
    })->with([
        'none' => [[], 'notfound', false],
        'a fresh install' => [['pve-enterprise' => true], 'notfound', false],
        'with a subscription' => [['pve-enterprise' => true], 'active', true],
        'without a subscription' => [['pve-enterprise' => true, 'pve-no-subscription' => true], 'notfound', true],
        'one turned off' => [['pve-no-subscription' => false], 'notfound', false],
    ]);

    it('keeps the rest when the node refuses one of the questions', function (): void {
        $node = Node::factory()->create(['pve_has_repository' => false]);
        fakeNodeVersion('9.2.4', Http::response(['data' => null], 403), Http::response(['data' => null], 501), Http::response(['data' => null], 403));

        app(NodeVersionService::class)->refresh($node);

        expect($node->refresh())
            ->pve_version->toBe('9.2.4')
            ->pve_has_repository->toBeFalse()
            ->pve_kernel_version->toBeNull()
            ->pve_checked_at->not->toBeNull();
    });

    it('asks only the nodes the status poll reaches', function (): void {
        Queue::fake();
        Node::factory()->create(['status' => NodeStatus::ONLINE]);
        Node::factory()->create(['status' => NodeStatus::UNREACHABLE]);

        $this->artisan('nodes:check-versions')->assertSuccessful();

        Queue::assertPushed(RefreshNodeVersionJob::class, 1);
    });

    it('asks a node just added on its first poll, and not again on the next', function (): void {
        Queue::fake();
        $node = Node::factory()->create();
        $poll = $this->mock(NodeStatusPollService::class);
        $poll->shouldReceive('handle')->andReturn(NodeStatus::ONLINE);

        (new PollNodeStatusJob($node->id))->handle($poll, app(UnmanagedGuestService::class));
        $node->update(['pve_version' => '9.2.4']);
        (new PollNodeStatusJob($node->id))->handle($poll, app(UnmanagedGuestService::class));

        Queue::assertPushed(RefreshNodeVersionJob::class, 1);
    });
});

describe('the Anchor update', function (): void {
    it('is the newest release for the kind of release the node runs', function (string $runs, ?string $offered): void {
        anchorReleases('1.1.0-beta.10', '1.0.2');

        expect(app(AnchorReleaseService::class)->updateFor($runs)?->version)->toBe($offered);
    })->with([
        'a prerelease' => ['1.1.0-beta.9', '1.1.0-beta.10'],
        'the newest prerelease' => ['1.1.0-beta.10', null],
        'a stable release' => ['1.0.1', '1.0.2'],
        'the newest stable release' => ['1.0.2', null],
        'a build that is not a release' => ['canary', null],
        'a build of the newest release' => ['1.1.0-beta.10+abc123', null],
        'a build of an older one' => ['1.1.0-beta.9+abc123', '1.1.0-beta.10'],
    ]);

    it('is for security below the release that checks the panel', function (): void {
        anchorReleases('0.1.0-alpha.6');
        $releases = app(AnchorReleaseService::class);

        expect($releases->updateFor('0.1.0-alpha.3'))->version->toBe('0.1.0-alpha.6')->isSecurityUpdate->toBeTrue()
            ->and($releases->updateFor('0.1.0-alpha.4'))->isSecurityUpdate->toBeFalse();
    });

    it('names a security update before the releases have been read', function (): void {
        $releases = app(AnchorReleaseService::class);

        expect($releases->updateFor('0.1.0-alpha.3'))
            ->version->toBe('0.1.0-alpha.4')
            ->releaseUrl->toBeNull()
            ->and($releases->updateFor('0.1.0-alpha.4'))->toBeNull();
    });
});

describe('the nodes list', function (): void {
    beforeEach(function (): void {
        anchorReleases('0.1.0-alpha.10');
        Node::factory()->create(['display_name' => 'current', 'agent_version' => '0.1.0-alpha.10', 'pve_version' => '9.2.4']);
        Node::factory()->create(['display_name' => 'old-anchor', 'agent_version' => '0.1.0-alpha.9', 'pve_version' => '9.2.4']);
        Node::factory()->create(['display_name' => 'old-proxmox', 'agent_version' => '0.1.0-alpha.10', 'pve_version' => '9.2.2', 'pve_update_version' => '9.2.4', 'pve_updates_count' => 23]);
        Node::factory()->create(['display_name' => 'old-kernel', 'agent_version' => '0.1.0-alpha.10', 'pve_version' => '9.2.4', 'pve_kernel_update_version' => '7.0.14-36', 'pve_updates_count' => 11]);
        Node::factory()->create(['display_name' => 'other-packages', 'agent_version' => '0.1.0-alpha.10', 'pve_version' => '9.2.4', 'pve_updates_count' => 4]);
        Node::factory()->create(['display_name' => 'insecure-anchor', 'agent_version' => '0.1.0-alpha.3', 'pve_version' => '9.2.4']);
        Node::factory()->create(['display_name' => 'waits-for-restart', 'agent_version' => '0.1.0-alpha.10', 'pve_version' => '9.2.4', 'pve_kernel_version' => '7.0.14-34', 'pve_kernel_pending_version' => '7.0.14-36']);
        Node::factory()->withoutAgent()->create(['display_name' => 'no-anchor']);
    });

    it('sends both versions and what each can move to, without asking anyone', function (): void {
        Http::fake();

        $nodes = collect($this->actingAs($this->admin)->getJson('/api/admin/nodes')->assertOk()->json('data'))->keyBy('display_name');

        expect($nodes['current'])->pve_version->toBe('9.2.4')->pve_update->toBeNull()->agent_update->toBeNull()
            ->and($nodes['old-proxmox']['pve_update'])->toMatchArray(['version' => '9.2.4', 'kernel_version' => null, 'qemu_version' => null, 'packages_count' => 23, 'has_repository' => true])
            ->and($nodes['old-kernel']['pve_update'])->toMatchArray(['version' => null, 'kernel_version' => '7.0.14-36', 'qemu_version' => null, 'packages_count' => 11])
            ->and($nodes['other-packages']['pve_update'])->toBeNull()
            ->and($nodes['waits-for-restart']['pve_update'])->toMatchArray(['kernel_version' => null, 'current_kernel_version' => '7.0.14-34', 'restart_kernel_version' => '7.0.14-36'])
            ->and($nodes['old-anchor']['agent_update'])->toBe([
                'version' => '0.1.0-alpha.10',
                'release_url' => 'https://github.com/ConvoyPanel/anchor/releases/tag/v0.1.0-alpha.10',
                'released_at' => '2026-12-23T00:00:00Z',
                'is_security_update' => false,
            ])
            ->and($nodes['no-anchor'])->pve_version->toBeNull()->agent_update->toBeNull();

        Http::assertNothingSent();
    });

    it('filters to the nodes with an update', function (string $filter, array $names): void {
        $response = $this->actingAs($this->admin)->getJson("/api/admin/nodes?filter[updates]={$filter}")->assertOk();

        expect(collect($response->json('data'))->pluck('display_name')->sort()->values()->all())->toBe($names);
    })->with([
        'anchor' => ['anchor', ['insecure-anchor', 'old-anchor']],
        'anchor for security' => ['anchor_security', ['insecure-anchor']],
        'proxmox' => ['proxmox', ['old-proxmox']],
        'kernel' => ['kernel', ['old-kernel', 'waits-for-restart']],
        'qemu' => ['qemu', []],
        'any of several' => ['anchor,proxmox,kernel', ['insecure-anchor', 'old-anchor', 'old-kernel', 'old-proxmox', 'waits-for-restart']],
    ]);

    it('counts them for the filter', function (): void {
        $this->actingAs($this->admin)->getJson('/api/admin/nodes/updates')
            ->assertOk()
            ->assertExactJson(['data' => ['anchor' => 2, 'anchor_security' => 1, 'proxmox' => 1, 'kernel' => 2, 'qemu' => 0]]);
    });
});
