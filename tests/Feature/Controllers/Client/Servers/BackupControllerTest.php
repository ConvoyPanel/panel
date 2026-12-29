<?php

use App\Enums\Audit\AuditEvent;
use App\Enums\Server\ServerPermission;
use App\Jobs\Server\MonitorBackupJob;
use App\Jobs\Server\MonitorBackupRestorationJob;
use App\Models\AuditLog;
use App\Models\Backup;
use App\Models\Server;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

function fakeStoppedServer(): void
{
    Http::fake([
        '*/status/current' => Http::response(
            file_get_contents(
                base_path('tests/Fixtures/Repositories/Server/GetStoppedServerStatusData.json'),
            ), 200,
        ),
        ...fakeRestorePreflight(),
        '*' => Http::response(['data' => 'dummy-upid'], 200),
    ]);
}

function testCreateBackup(
    bool $useSecondUser = false,
    bool $secondUserIsAdmin = false,
): Closure {
    return function () use ($useSecondUser, $secondUserIsAdmin): void {
        Http::fake([
            '*/config' => Http::response(serverConfigFixture()),
            '*' => Http::response(['data' => 'upid'], 200),
        ]);

        [$user, $_, $server] = createServerModel();

        if ($useSecondUser) {
            $user = User::factory()->create([
                'is_root_admin' => $secondUserIsAdmin,
            ]);
        }

        $response = $this->actingAs($user)->postJson(
            "/api/client/v1/servers/{$server->uuid}/backups",
            [
                'name' => 'Test Backup',
                'mode' => 'snapshot',
                'compression_type' => 'none',
                'is_locked' => false,
            ],
        );

        if ($useSecondUser && ! $secondUserIsAdmin) {
            $response->assertNotFound();

            return;
        }

        $response->assertCreated()
            ->assertJsonPath('data.name', 'Test Backup')
            ->assertJsonPath('data.is_locked', false);

        Queue::assertPushed(
            MonitorBackupJob::class,
            fn (MonitorBackupJob $job) => $job->backup->fresh()->task_upid === $job->upid,
        );
    };
}

function testRestoreBackups(
    bool $useSecondUser = false,
    bool $secondUserIsAdmin = false,
): Closure {
    return function () use ($useSecondUser, $secondUserIsAdmin): void {
        fakeStoppedServer();

        [$user, $_, $server] = createServerModel();

        if ($useSecondUser) {
            $user = User::factory()->create([
                'is_root_admin' => $secondUserIsAdmin,
            ]);
        }

        $backup = Backup::factory()->create([
            'is_locked' => false,
            'server_id' => $server->id,
            'storage_id' => $server->storage_id,
        ]);

        $response = $this->actingAs($user)->postJson(
            "/api/client/v1/servers/{$server->uuid}/backups/{$backup->uuid}/restore",
        );

        if ($useSecondUser && ! $secondUserIsAdmin) {
            $response->assertNotFound();

            return;
        }

        $response->assertNoContent();

        Queue::assertPushed(MonitorBackupRestorationJob::class);
    };
}

function testDeleteBackups(
    bool $useSecondUser = false,
    bool $secondUserIsAdmin = false,
): Closure {
    return function () use ($useSecondUser, $secondUserIsAdmin): void {
        fakeProxmox();

        [$user, $_, $server] = createServerModel();

        if ($useSecondUser) {
            $user = User::factory()->create([
                'is_root_admin' => $secondUserIsAdmin,
            ]);
        }

        $backup = Backup::factory()->create([
            'is_locked' => false,
            'server_id' => $server->id,
        ]);

        $response = $this->actingAs($user)->deleteJson(
            "/api/client/v1/servers/{$server->uuid}/backups/{$backup->uuid}",
        );

        if ($useSecondUser && ! $secondUserIsAdmin) {
            $response->assertNotFound();

            return;
        }

        $response->assertNoContent();
    };
}

it('can create backups', testCreateBackup());

it('persists the requested backup lock', function (): void {
    Http::fake([
        '*/config' => Http::response(serverConfigFixture()),
        '*' => Http::response(['data' => 'upid'], 200),
    ]);

    [$user, $_, $server] = createServerModel();

    $this->actingAs($user)->postJson(
        "/api/client/v1/servers/{$server->uuid}/backups",
        [
            'name' => 'Locked Backup',
            'mode' => 'snapshot',
            'compression_type' => 'zstd',
            'is_locked' => true,
        ],
    )
        ->assertCreated()
        ->assertJsonPath('data.is_locked', true);

    $this->assertDatabaseHas('backups', [
        'server_id' => $server->id,
        'name' => 'Locked Backup',
        'is_locked' => true,
    ]);
});

it('can restore backups', testRestoreBackups());

it('can delete backups', testDeleteBackups());

/*
 * Nothing in the restore/delete path compares the backup's owner to the server
 * in the URL: neither form request inspects {backup}, BackupController passes
 * both straight through, and BackupDeletionService::handle() isn't even given
 * the server. The scoped route-model binding on the /api/client/v1 group
 * (RouteServiceProvider) is the only thing that resolves {backup} through
 * {server}, so these tests assert the 404 *and* that nothing reached Proxmox —
 * a status code alone wouldn't catch a regression that 404s after acting.
 */
describe('other servers', function (): void {
    beforeEach(function (): void {
        [$_, $_, $server] = createServerModel();

        // Restorable and unlocked, so a passing test can only mean the request
        // was rejected on ownership rather than on the backup's own state.
        $this->backup = Backup::factory()->for($server)->create([
            // Successful, in next's terms: the failure reason column is empty.
            'error_code' => null,
            'is_locked' => false,
        ]);
    });

    it("can't restore another's backup", function (): void {
        fakeStoppedServer();

        [$user, $_, $server] = createServerModel();

        $response = $this->actingAs($user)->postJson(
            "/api/client/v1/servers/{$server->uuid}/backups/{$this->backup->uuid}/restore",
        );

        $response->assertNotFound();

        Http::assertNothingSent();
        Queue::assertNotPushed(MonitorBackupRestorationJob::class);
        expect($server->refresh()->status)->toBeNull();
    });

    it("can't delete another's backup", function (): void {
        Http::fake([
            '*/config' => Http::response(serverConfigFixture()),
            '*' => Http::response(['data' => 'upid'], 200),
        ]);

        [$user, $_, $server] = createServerModel();

        $response = $this->actingAs($user)->deleteJson(
            "/api/client/v1/servers/{$server->uuid}/backups/{$this->backup->uuid}",
        );

        $response->assertNotFound();

        Http::assertNothingSent();
        $this->assertDatabaseHas('backups', ['id' => $this->backup->id]);
    });
});

/*
 * The caller genuinely owns {server} here, so AuthenticateServerAccess and the
 * ServerPolicy both pass — only the scoped binding rejects the mismatched
 * {backup}. That isolates the control the cases above depend on.
 */
describe('another server owned by the same user', function (): void {
    beforeEach(function (): void {
        [$user, $node, $server] = createServerModel();

        $this->user = $user;
        $this->server = $server;
        $this->otherServer = Server::factory()->create([
            'user_id' => $user->id,
            'node_id' => $node->id,
            // ServerFactory picks a random vmid and both servers share a node,
            // so pin it rather than leave a collision to chance.
            'vmid' => $server->vmid + 1,
        ]);
        $this->backup = Backup::factory()->for($this->otherServer)->create([
            // Successful, in next's terms: the failure reason column is empty.
            'error_code' => null,
            'is_locked' => false,
        ]);
    });

    it("can't restore a backup belonging to the user's other server", function (): void {
        fakeStoppedServer();

        $response = $this->actingAs($this->user)->postJson(
            "/api/client/v1/servers/{$this->server->uuid}/backups/{$this->backup->uuid}/restore",
        );

        $response->assertNotFound();

        Http::assertNothingSent();
        Queue::assertNotPushed(MonitorBackupRestorationJob::class);
        expect($this->server->refresh()->status)->toBeNull();
    });

    it("can't delete a backup belonging to the user's other server", function (): void {
        Http::fake([
            '*/config' => Http::response(serverConfigFixture()),
            '*' => Http::response(['data' => 'upid'], 200),
        ]);

        $response = $this->actingAs($this->user)->deleteJson(
            "/api/client/v1/servers/{$this->server->uuid}/backups/{$this->backup->uuid}",
        );

        $response->assertNotFound();

        Http::assertNothingSent();
        $this->assertDatabaseHas('backups', ['id' => $this->backup->id]);
    });
});

describe('admin', function (): void {
    it('can create backups', testCreateBackup(true, true));

    it('can restore backups', testRestoreBackups(true, true));

    it('can delete backups', testDeleteBackups(true, true));
});

describe('unauthorized users', function (): void {
    it("can't create backups", testCreateBackup(true));

    it("can't restore backups", testRestoreBackups(true));

    it("can't delete backups", testDeleteBackups(true));
});

describe('index quota totals', function (): void {
    it('reports count and size across every non-failed backup, not just the page', function (): void {
        [$user, $_, $server] = createServerModel();

        Backup::factory()->count(2)->create([
            'server_id' => $server->id,
            'size' => 4 * 1024 * 1024,
            'completed_at' => now(),
            'error_code' => null,
        ]);

        // Failed backups are excluded from both figures.
        Backup::factory()->create([
            'server_id' => $server->id,
            'size' => 512 * 1024 * 1024,
            'completed_at' => now(),
            'error_code' => 'other',
        ]);

        $response = $this->actingAs($user)->getJson(
            "/api/client/v1/servers/{$server->uuid}/backups?per_page=1",
        );

        $response->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.backup_count', 2)
            ->assertJsonPath('meta.backup_size', 8 * 1024 * 1024);
    });
});

it('says how far a backup is only while it runs', function (?string $completedAt, ?int $progress): void {
    [$user, , $server] = createServerModel();
    Backup::factory()->for($server)->create(['completed_at' => $completedAt, 'progress' => 83]);

    $this->actingAs($user)->getJson("/api/client/v1/servers/{$server->uuid}/backups")
        ->assertOk()
        ->assertJsonPath('data.0.progress', $progress);
})->with([
    'running' => [null, 83],
    'finished' => ['2026-12-24 03:00:00', null],
]);

describe('limits', function (): void {
    $store = fn () => test()->actingAs(test()->user)->postJson(
        '/api/client/v1/servers/'.test()->server->uuid.'/backups',
        ['name' => 'One more', 'mode' => 'snapshot', 'compression_type' => 'zstd', 'is_locked' => false],
    );

    beforeEach(function (): void {
        Http::fake(['*/config' => Http::response(serverConfigFixture()), '*' => Http::response(['data' => 'upid'], 200)]);
        [$this->user, , $this->server] = createServerModel();
    });

    it('refuses a backup once the storage allowance is used', function () use ($store): void {
        $this->server->update(['backup_size_limit' => 10 * 1024 ** 3]);
        Backup::factory()->for($this->server)->create(['size' => 10 * 1024 ** 3]);

        $store()->assertConflict()->assertJsonPath('code', 'backup_storage_full');

        Http::assertNothingSent();
    });

    it('refuses a backup at the limit of backups', function (int $limit, string $message) use ($store): void {
        $this->server->update(['backup_count_limit' => $limit]);
        Backup::factory()->count($limit)->for($this->server)->create(['created_at' => now()->subDay()]);

        $store()->assertConflict()
            ->assertJsonPath('code', 'too_many_backups')
            ->assertJsonPath('message', $message);
    })->with([
        [1, 'Cannot create a new backup, this server has reached its limit of 1 backup.'],
        [2, 'Cannot create a new backup, this server has reached its limit of 2 backups.'],
    ]);

    it('allows one while there is room, and without a limit', function () use ($store): void {
        Backup::factory()->for($this->server)->create(['size' => 9 * 1024 ** 3, 'created_at' => now()->subDay()]);

        $this->server->update(['backup_size_limit' => 10 * 1024 ** 3]);
        $store()->assertCreated();

        $this->server->update(['backup_size_limit' => -1]);
        $store()->assertCreated();
    });

    it('does not count a failed backup', function () use ($store): void {
        $this->server->update(['backup_size_limit' => 10 * 1024 ** 3]);
        Backup::factory()->for($this->server)->create(['size' => 10 * 1024 ** 3, 'error_code' => 'other']);

        $store()->assertCreated();
    });

    it('checks the limits with the server locked, so parallel requests are counted one by one', function () use ($store): void {
        DB::enableQueryLog();

        $store()->assertCreated();

        $queries = collect(DB::getQueryLog())->pluck('query');
        $lock = $queries->search(fn (string $sql) => str_contains($sql, '"servers"') && str_ends_with($sql, 'for update'));
        $count = $queries->search(fn (string $sql) => str_contains($sql, 'count(*)') && str_contains($sql, '"backups"'));

        expect($lock)->not->toBeFalse()
            ->and($count)->toBeGreaterThan($lock);
    });
});

describe('locking', function (): void {
    beforeEach(function (): void {
        fakeProxmox();
        [$this->user, , $this->server] = createServerModel();
        $this->backup = Backup::factory()->for($this->server)->create(['is_locked' => true]);
        $this->url = "/api/client/v1/servers/{$this->server->uuid}/backups/{$this->backup->uuid}";
    });

    it('unlocks a locked backup, which can then be deleted', function (): void {
        $this->actingAs($this->user)->deleteJson($this->url)->assertConflict()->assertJsonPath('code', 'backup_locked');

        $this->patchJson($this->url, ['is_locked' => false])
            ->assertOk()
            ->assertJsonPath('data.is_locked', false);

        $this->deleteJson($this->url)->assertNoContent();

        expect(AuditLog::query()->orderBy('id')->pluck('event')->all())
            ->toBe([AuditEvent::SERVER_BACKUP_UNLOCKED, AuditEvent::SERVER_BACKUP_DELETED]);
    });

    it('locks one again', function (): void {
        $this->backup->update(['is_locked' => false]);

        $this->actingAs($this->user)->patchJson($this->url, ['is_locked' => true])->assertOk();

        expect($this->backup->fresh()->is_locked)->toBeTrue();
    });

    it('needs the permission to delete backups', function (): void {
        $this->actingAs(subuser($this->server, [ServerPermission::BACKUP_READ, ServerPermission::BACKUP_CREATE]))
            ->patchJson($this->url, ['is_locked' => false])
            ->assertForbidden();
    });
});

it('deletes a failed backup that never got a file, without asking Proxmox', function (): void {
    Http::fake();
    [$user, , $server] = createServerModel();
    $backup = Backup::factory()->for($server)->create(['file_name' => null, 'error_code' => 'other', 'is_locked' => false]);

    $this->actingAs($user)
        ->deleteJson("/api/client/v1/servers/{$server->uuid}/backups/{$backup->uuid}")
        ->assertNoContent();

    Http::assertNothingSent();
    $this->assertDatabaseMissing('backups', ['id' => $backup->id]);
});

it('counts deleted backups toward the throttle', function (): void {
    config(['backups.throttles.limit' => 2, 'backups.throttles.period' => 600]);
    fakeProxmox();
    [$user, , $server] = createServerModel();
    $server->update(['backup_count_limit' => -1, 'backup_size_limit' => -1]);
    $url = "/api/client/v1/servers/{$server->uuid}/backups";
    $body = ['name' => 'One', 'mode' => 'snapshot', 'compression_type' => 'none', 'is_locked' => false];
    $this->actingAs($user);

    foreach ([1, 2] as $_) {
        $this->postJson($url, $body)->assertCreated();
        $backup = Backup::query()->where('server_id', $server->id)->sole();
        $backup->update(['completed_at' => now(), 'file_name' => 'vzdump-qemu-100-2026_12_24-03_00_00.vma.zst']);
        $this->deleteJson("{$url}/{$backup->uuid}")->assertNoContent();
        $this->travel(5)->minutes();
    }

    // The first is out of the window by now, the second isn't.
    $this->travel(-1)->minutes();
    $this->postJson($url, $body)->assertTooManyRequests();
    $this->travel(2)->minutes();
    $this->postJson($url, $body)->assertCreated();
});
