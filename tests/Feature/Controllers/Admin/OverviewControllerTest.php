<?php

use App\Data\Cluster\NodeResourceData;
use App\Data\Cluster\StorageResourceData;
use App\Enums\Network\AddressState;
use App\Enums\Network\AddressStateReason;
use App\Enums\Node\ConnectionErrorCode;
use App\Enums\Node\NodeStatus;
use App\Enums\Server\Backup\BackupErrorCode;
use App\Enums\Server\ServerLifecycle;
use App\Jobs\Maintenance\RecordWorkerRunJob;
use App\Models\Address;
use App\Models\AddressBlock;
use App\Models\AddressBlockGroup;
use App\Models\Backup;
use App\Models\ISO;
use App\Models\Node;
use App\Models\Server;
use App\Models\ServerDisk;
use App\Models\Storage;
use App\Models\User;
use App\Services\Admin\BackgroundJobs;
use App\Services\Admin\OverviewService;
use App\Services\Admin\PanelHealthService;
use App\Services\Nodes\NodeResourceSnapshotCache;
use App\Settings\MailSettings;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    // The metrics are cached; keep each case isolated from the others.
    Cache::flush();
});

it('names a proxy the panel doesn\'t trust', function (): void {
    $admin = User::factory()->create(['is_root_admin' => true]);
    $proxy = fn (string $address, array $headers = ['X-Forwarded-For' => '203.0.113.9']) => $this->actingAs($admin)
        ->withServerVariables(['REMOTE_ADDR' => $address])
        ->getJson('/api/admin/overview', $headers)
        ->assertOk()
        ->json('data.panel.untrusted_proxy');

    expect($proxy('172.18.0.1'))->toBe('172.18.0.1')
        // Straight to the panel, or a visitor who sends the header.
        ->and($proxy('172.18.0.1', []))->toBeNull()
        ->and($proxy('9.9.9.9'))->toBeNull();

    config(['trustedproxy.proxies' => '172.16.0.0/12']);
    expect($proxy('172.18.0.1'))->toBeNull();
});

it('reads the panel\'s disk and the expiry of a certificate of the admin\'s own', function (): void {
    $file = storage_path('framework/testing/own.pem');
    @mkdir(dirname($file), recursive: true);
    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    openssl_x509_export(openssl_csr_sign(openssl_csr_new(['commonName' => 'panel'], $key), null, $key, 9), $pem);
    file_put_contents($file, $pem);
    $health = app(PanelHealthService::class);

    expect(round(now()->diffInDays($health->certificateExpiry($file))))->toBe(9.0);

    file_put_contents($file, '');
    expect($health->certificateExpiry($file))->toBeNull()
        ->and($health->certificateExpiry($file.'.missing'))->toBeNull()
        ->and($health->check(request()))
        ->diskPercent->toBeBetween(0.0, 100.0)
        ->diskFree->toBeGreaterThan(0);
});

it('returns overview metrics for admins', function (): void {
    $admin = User::factory()->create(['is_root_admin' => true]);
    $node = Node::factory()->create(['memory' => 64 * 1024 * 1024 * 1024]);
    app(NodeResourceSnapshotCache::class)->put($node, new NodeResourceData(
        nodeName: $node->name,
        status: 'online',
        cpuCount: 16,
        cpuUsed: 0.25,
        memoryTotal: 64 * 1024 * 1024 * 1024,
        memoryUsed: 16 * 1024 * 1024 * 1024,
        diskTotal: 256 * 1024 * 1024 * 1024,
        diskUsed: 64 * 1024 * 1024 * 1024,
        uptimeInSeconds: 86400,
    ));

    // One VM-disk storage with a known size, attached to the node; both servers live on
    // it, so the fleet storage total is deterministic. (Incidental storages the backup/ISO
    // factories spin up aren't node-attached, so they're excluded.)
    $storage = Storage::factory()->create([
        'size' => 500 * 1024 * 1024 * 1024,
        'pve_content' => 'images',
    ]);
    $node->storages()->attach($storage);

    $ready = Server::factory()->for($node)->for($admin)->create([
        'storage_id' => $storage->id,
        'lifecycle' => ServerLifecycle::READY->value,
        'memory' => 8 * 1024 * 1024 * 1024,
        'disk' => 32 * 1024 * 1024 * 1024,
    ]);
    Server::factory()->for($node)->for($admin)->create([
        'storage_id' => $storage->id,
        'lifecycle' => ServerLifecycle::INSTALL_FAILED->value,
        'memory' => 4 * 1024 * 1024 * 1024,
        'disk' => 16 * 1024 * 1024 * 1024,
    ]);

    $block = AddressBlock::factory()->create([
        'base_ip' => '10.0.0.0',
        'gateway' => '10.0.0.1',
        'prefix_length_from' => 29,
        'prefix_length_to' => 32,
    ]);
    // Three that nobody can have, one assigned, one an admin holds and three free.
    foreach (['10.0.0.0', '10.0.0.1', '10.0.0.7'] as $ip) {
        Address::factory()->for($block)->systemReserved()->create(['ip' => $ip]);
    }
    Address::factory()->for($block)->create(['ip' => '10.0.0.2', 'server_id' => $ready->id]);
    Address::factory()->for($block)->create(['ip' => '10.0.0.3', 'state' => AddressState::Reserved]);
    foreach (['10.0.0.4', '10.0.0.5', '10.0.0.6'] as $ip) {
        Address::factory()->for($block)->create(['ip' => $ip]);
    }
    // Addresses are made as needed here, so there is no total to count them against.
    Address::factory()->for(AddressBlock::factory()->ipv6())->create(['ip' => '2001:db8::5', 'server_id' => $ready->id]);

    Backup::factory()->for($ready)->create(['completed_at' => now(), 'error_code' => null]);
    Backup::factory()->for($ready)->create(['completed_at' => now(), 'error_code' => BackupErrorCode::OTHER, 'error_message' => 'boom']);

    // A library entry belongs to no storage at all now, so it cannot skew the
    // storage total however it is counted.
    ISO::factory()->create();

    $this->actingAs($admin)->getJson('/api/admin/overview')
        ->assertOk()
        ->assertJsonPath('data.summary.servers', 2)
        ->assertJsonPath('data.summary.nodes', 1)
        ->assertJsonPath('data.summary.failed_servers', 1)
        ->assertJsonPath('data.servers.ready', 1)
        ->assertJsonPath('data.servers.failed', 1)
        ->assertJsonPath('data.memory.allocated', 12 * 1024 * 1024 * 1024)
        ->assertJsonPath('data.memory.total', 64 * 1024 * 1024 * 1024)
        ->assertJsonPath('data.storage.allocated', 48 * 1024 * 1024 * 1024)
        ->assertJsonPath('data.storage.total', 500 * 1024 * 1024 * 1024)
        ->assertJsonPath('data.addresses.pools', 2)
        ->assertJsonPath('data.addresses.total', 5)
        ->assertJsonPath('data.addresses.in_use', 2)
        ->assertJsonPath('data.addresses.assigned', 1)
        ->assertJsonPath('data.addresses.available', 3)
        ->assertJsonPath('data.backups.total', 2)
        ->assertJsonPath('data.backups.successful', 1)
        ->assertJsonPath('data.backups.failed', 1)
        ->assertJsonPath('data.isos.total', 1)
        // Nothing is ever pending: a library entry is complete when it exists,
        // and no per-node download has to succeed first.
        ->assertJsonPath('data.isos.pending', 0)
        ->assertJsonPath('data.nodes.0.servers', 2)
        ->assertJsonPath('data.nodes.0.memory.allocated', 12 * 1024 * 1024 * 1024)
        ->assertJsonPath('data.nodes.0.memory.total', 64 * 1024 * 1024 * 1024)
        ->assertJsonPath('data.nodes.0.resources.cpu.percent', 25)
        ->assertJsonPath('data.nodes.0.resources.memory.used', 16 * 1024 * 1024 * 1024)
        ->assertJsonPath('data.nodes.0.resources.memory.percent', 25)
        ->assertJsonPath('data.nodes.0.resources.disk.used', 64 * 1024 * 1024 * 1024)
        ->assertJsonPath('data.nodes.0.resources.disk.percent', 25);

    // The endpoint caches OverviewData; node rows must remain a plain array after cache hydration.
    $this->actingAs($admin)->getJson('/api/admin/overview')
        ->assertOk()
        ->assertJsonPath('data.nodes.0.servers', 2);
});

it('counts servers restoring from a backup', function (): void {
    $admin = User::factory()->create(['is_root_admin' => true]);
    $node = Node::factory()->create();

    Server::factory()->for($node)->for($admin)->create([
        'lifecycle' => ServerLifecycle::RESTORING_BACKUP->value,
    ]);

    $this->actingAs($admin)->getJson('/api/admin/overview')
        ->assertOk()
        ->assertJsonPath('data.servers.restoring', 1);
});

it('exposes each node datastore the poller recorded', function (): void {
    $admin = User::factory()->create(['is_root_admin' => true]);
    $node = Node::factory()->create();

    app(NodeResourceSnapshotCache::class)->put(
        $node,
        new NodeResourceData(
            nodeName: $node->name,
            status: 'online',
            cpuCount: 8,
            cpuUsed: 0.1,
            memoryTotal: 100,
            memoryUsed: 10,
            diskTotal: 100,
            diskUsed: 10,
            uptimeInSeconds: 60,
        ),
        collect([
            new StorageResourceData(
                name: 'local',
                nodeName: $node->name,
                used: 25,
                total: 100,
                status: 'available',
                shared: false,
            ),
            new StorageResourceData(
                name: 'nfs-dead',
                nodeName: $node->name,
                used: 0,
                total: 0,
                status: 'unknown',
                shared: true,
            ),
        ]),
    );

    $this->actingAs($admin)->getJson('/api/admin/overview')
        ->assertOk()
        ->assertJsonPath('data.nodes.0.resources.datastores.0.name', 'local')
        ->assertJsonPath('data.nodes.0.resources.datastores.0.usage.percent', 25)
        ->assertJsonPath('data.nodes.0.resources.datastores.0.online', true)
        ->assertJsonPath('data.nodes.0.resources.datastores.1.name', 'nfs-dead')
        ->assertJsonPath('data.nodes.0.resources.datastores.1.online', false)
        ->assertJsonPath('data.nodes.0.resources.datastores.1.shared', true);
});

it('requires an admin user', function (): void {
    $user = User::factory()->create(['is_root_admin' => false]);

    $this->actingAs($user)->getJson('/api/admin/overview')
        ->assertForbidden();
});

it('counts fleet storage from what the poll observed, not what was typed', function (): void {
    $admin = User::factory()->create(['is_root_admin' => true]);
    $node = Node::factory()->create();

    // Declared 100 GiB, actually 250 GiB. Every other page reads the observed
    // figure; the dashboard disagreeing with them would be the bug.
    $observed = Storage::factory()->create([
        'size' => 100 * 1024 * 1024 * 1024,
        'pve_content' => 'images',
    ]);

    // Never polled, so the declared size is the best answer there is.
    $declaredOnly = Storage::factory()->create([
        'size' => 50 * 1024 * 1024 * 1024,
        'pve_content' => 'images',
    ]);

    $node->storages()->attach([
        $observed->id => [
            'discovered_total' => 250 * 1024 * 1024 * 1024,
            'discovered_used' => 0,
            'discovered_at' => now(),
        ],
        $declaredOnly->id => [],
    ]);

    $this->actingAs($admin)->getJson('/api/admin/overview')
        ->assertOk()
        ->assertJsonPath('data.storage.total', 300 * 1024 * 1024 * 1024);
});

it('counts a shared pool once however many nodes mount it', function (): void {
    $admin = User::factory()->create(['is_root_admin' => true]);
    $shared = Storage::factory()->create([
        'size' => 200 * 1024 * 1024 * 1024,
        'pve_content' => 'images',
    ]);

    foreach (range(1, 3) as $ignored) {
        Node::factory()->create()->storages()->attach($shared);
    }

    $this->actingAs($admin)->getJson('/api/admin/overview')
        ->assertOk()
        ->assertJsonPath('data.storage.total', 200 * 1024 * 1024 * 1024);
});

it('counts the storages on one disk of a node once', function (): void {
    $admin = User::factory()->create(['is_root_admin' => true]);
    $gib = 1024 ** 3;

    $observe = function (Node $node, int $total, int $used) use ($gib): void {
        $node->storages()->attach(Storage::factory()->create(['size' => $gib, 'pve_content' => 'images']), [
            'discovered_total' => $total * $gib,
            'discovered_used' => $used,
            'discovered_at' => now(),
        ]);
    };

    $first = Node::factory()->create();
    $observe($first, 100, 40 * $gib);
    // The same file system, read a moment later.
    $observe($first, 100, 40 * $gib + 4096);
    $observe($first, 500, 40 * $gib);
    // Another node's disk of the same size is another disk, and so are two empty ones.
    $second = Node::factory()->create();
    $observe($second, 100, 40 * $gib);
    $observe($second, 200, 0);
    $observe($second, 200, 0);

    $this->actingAs($admin)->getJson('/api/admin/overview')
        ->assertOk()
        ->assertJsonPath('data.storage.total', 1100 * $gib);
});

it('lists the storages that are nearly full, the fullest first', function (): void {
    $this->actingAs(User::factory()->create(['is_root_admin' => true]));
    $gib = 1024 ** 3;
    $reading = fn (float $used, int $total, $at = null) => [
        'discovered_total' => $total * $gib,
        'discovered_used' => (int) ($used * $gib),
        'discovered_at' => $at ?? now(),
    ];
    $storage = fn (string $name, bool $shared = false) => Storage::factory()->create(['name' => $name, 'display_name' => null, 'is_pve_shared' => $shared]);
    [$first, $second] = Node::factory()->count(2)->create();

    // One definition, but a disk of its own on each node: only the first one's is full.
    $local = $storage('local-lvm');
    $first->storages()->attach($local, $reading(10.6, 12));
    $second->storages()->attach($local, $reading(2, 12));
    foreach ([$first, $second] as $node) {
        ServerDisk::factory()->for(Server::factory()->for($node))->create(['storage_id' => $local->id, 'size' => 26 * $gib]);
    }

    // One pool, however many nodes read it.
    $shared = $storage('ceph', shared: true);
    $first->storages()->attach($shared, $reading(96, 100));
    $second->storages()->attach($shared, $reading(96, 100));

    $first->storages()->attach($storage('roomy'), $reading(84.9, 100));
    // A reading from hours ago says nothing about now.
    $first->storages()->attach($storage('old'), $reading(99, 100, now()->subHours(3)));
    $first->storages()->attach($storage('never-read'));

    $this->getJson('/api/admin/overview')
        ->assertOk()
        ->assertJsonCount(2, 'data.full_storages')
        ->assertJsonPath('data.full_storages.0.name', 'ceph')
        ->assertJsonPath('data.full_storages.0.node', null)
        ->assertJsonPath('data.full_storages.0.percent', 96)
        ->assertJsonPath('data.full_storages.1', [
            'id' => $local->id,
            'name' => 'local-lvm',
            'node' => $first->display_name,
            'used' => (int) (10.6 * $gib),
            'total' => 12 * $gib,
            'percent' => 88.33,
            'allocated' => 26 * $gib,
        ]);

    // From the cache as well.
    expect($this->getJson('/api/admin/overview')->json('data.full_storages'))->toHaveCount(2)
        ->and($this->getJson('/api/admin/overview')->json('data.low_address_pools'))->toBe([]);
});

it('lists the address pools with less than a tenth left', function (): void {
    $this->actingAs(User::factory()->create(['is_root_admin' => true]));

    $pool = function (string $name, int $taken) {
        $group = AddressBlockGroup::factory()->create(['name' => $name]);
        $block = AddressBlock::factory()->for($group)->create(['base_ip' => '10.0.0.0', 'gateway' => '10.0.0.1', 'prefix_length_from' => 28, 'prefix_length_to' => 32]);
        $server = Server::factory()->create();

        foreach (range(0, 15) as $index) {
            Address::factory()->for($block)->create([
                'ip' => "10.0.0.{$index}",
                'prefix_length' => 28,
                'server_id' => $index > 1 && $index < 15 && $index - 1 <= $taken ? $server->id : null,
                'state' => match (true) {
                    in_array($index, [0, 1, 15], true) => AddressState::Reserved,
                    $index - 1 <= $taken => AddressState::Assigned,
                    default => AddressState::Available,
                },
                'state_reason' => in_array($index, [0, 1, 15], true) ? AddressStateReason::System : null,
            ]);
        }

        return $group;
    };

    // 13 addresses to give out in each.
    $low = $pool('low', 12);
    $pool('enough', 11);
    $empty = $pool('empty', 13);
    // An IPv6 pool has no size to run out of.
    AddressBlock::factory()->ipv6()->for($low)->create();
    AddressBlockGroup::factory()->create();

    $this->getJson('/api/admin/overview')
        ->assertOk()
        ->assertJsonPath('data.low_address_pools', [
            ['id' => $empty->id, 'name' => 'empty', 'left' => 0, 'total' => 13],
            ['id' => $low->id, 'name' => 'low', 'left' => 1, 'total' => 13],
        ]);
});

it('names the server when only one failed', function (): void {
    $admin = User::factory()->create(['is_root_admin' => true]);
    $failed = Server::factory()->for($admin)->create(['lifecycle' => ServerLifecycle::INSTALL_FAILED]);
    Server::factory()->for($admin)->create(['lifecycle' => ServerLifecycle::DEFERRED_OS_SELECTION]);

    $overview = fn () => $this->actingAs($admin)->getJson('/api/admin/overview')->assertOk();

    $overview()
        ->assertJsonPath('data.servers.waiting', 1)
        ->assertJsonPath('data.servers.failed', 1)
        ->assertJsonPath('data.servers.only_failed.id', $failed->id)
        ->assertJsonPath('data.servers.only_failed.lifecycle', 'install_failed')
        ->assertJsonPath('data.servers.only_flagged', null);

    Server::factory()->for($admin)->create(['lifecycle' => ServerLifecycle::MIGRATION_FAILED]);
    Cache::flush();

    $overview()
        ->assertJsonPath('data.servers.failed', 2)
        ->assertJsonPath('data.servers.only_failed', null);
});

it('says since when a node has been unreachable', function (): void {
    $this->freezeSecond();
    $admin = User::factory()->create(['is_root_admin' => true]);
    Node::factory()->create([
        'status' => NodeStatus::UNREACHABLE,
        'status_code' => ConnectionErrorCode::CONNECTION_REFUSED,
        'status_checked_at' => now(),
        'last_seen_at' => now()->subHour(),
    ]);

    $this->actingAs($admin)->getJson('/api/admin/overview')
        ->assertOk()
        ->assertJsonPath('data.nodes.0.status_code', 'connection_refused')
        ->assertJsonPath('data.nodes.0.last_seen_at', now()->subHour()->toIso8601String());
});

describe('background jobs', function (): void {
    beforeEach(function (): void {
        $this->freezeSecond();
        $this->admin = User::factory()->create(['is_root_admin' => true]);
        $this->stopped = fn () => $this->actingAs($this->admin)
            ->getJson('/api/admin/overview')
            ->assertOk()
            ->json('data.background_jobs');
        // What the schedule runs every minute. The queue is faked, so the worker's part is up to the test.
        $this->minutePasses = function (bool $worker): void {
            $this->travel(1)->minutes();
            app(BackgroundJobs::class)->schedulerRan();

            if ($worker) {
                (new RecordWorkerRunJob)->handle(app(BackgroundJobs::class));
            }
        };
    });

    it('says nothing while they run', function (): void {
        foreach (range(1, 10) as $ignored) {
            ($this->minutePasses)(worker: true);
            expect(($this->stopped)())->toBeNull();
        }
    });

    it('notices a scheduler that stopped, at once and not with the cached figures', function (): void {
        ($this->minutePasses)(worker: true);
        $since = now()->toIso8601String();
        expect(($this->stopped)())->toBeNull();

        $this->travel(3)->minutes();
        // The figures were cached a moment before.
        app(OverviewService::class)->metrics();

        expect(($this->stopped)())->toBe(['since' => $since, 'scheduler_stopped' => true]);
    });

    it('notices a worker that stopped while the scheduler runs', function (): void {
        ($this->minutePasses)(worker: true);
        $since = now()->toIso8601String();

        foreach (range(1, 3) as $ignored) {
            ($this->minutePasses)(worker: false);
        }

        expect(($this->stopped)())->toBe(['since' => $since, 'scheduler_stopped' => false]);
    });

    it('waits after the cache was emptied before it says anything', function (): void {
        expect(($this->stopped)())->toBeNull();

        $since = now()->toIso8601String();
        $this->travel(3)->minutes();

        expect(($this->stopped)())->toBe(['since' => $since, 'scheduler_stopped' => true]);
    });

    it('is recorded every minute', function (): void {
        $event = collect(app(Schedule::class)->events())->first(fn ($event) => $event->description === 'background-jobs:record');

        expect($event?->expression)->toBe('* * * * *');

        $event->run(app());
        Queue::assertPushedOn(null, RecordWorkerRunJob::class);
    });
});

it('checks the setup steps off one by one until none is left', function (): void {
    $this->actingAs(User::factory()->create(['is_root_admin' => true]));
    $setup = fn () => $this->getJson('/api/admin/overview')->assertOk()->json('data.setup');

    expect(array_filter($setup()))->toBe([]);

    $node = Node::factory()->create();
    AddressBlock::factory()->create();
    expect(array_keys(array_filter($setup())))->toBe(['has_node', 'has_addresses']);

    $this->postJson('/api/admin/settings/mail/skip')->assertNoContent();
    expect(array_keys(array_filter($setup())))->toBe(['has_node', 'has_addresses', 'is_mail_skipped']);

    // Created or imported, a server shows that the steps before it are done.
    $server = Server::factory()->for($node)->create();
    expect($setup())->toBeNull();

    $settings = app(MailSettings::class);
    $settings->is_skipped = false;
    $settings->save();
    expect(array_keys(array_filter($setup(), fn (bool $done) => ! $done)))->toBe(['has_mail', 'is_mail_skipped']);

    $settings->host = 'smtp.example.com';
    $settings->save();
    expect($setup())->toBeNull();

    $server->delete();
    expect($setup())->not->toBeNull();
});
