<?php

use App\Enums\Admin\AdminPermission;
use App\Enums\Audit\AuditEvent;
use App\Enums\Server\ServerPermission;
use App\Models\AuditLog;
use App\Models\Backup;
use App\Models\BackupPolicy;
use App\Models\BackupPolicyOverride;
use App\Models\BackupSchedule;
use App\Models\Node;
use App\Models\Storage;
use App\Support\Backups\ServerBackupSchedules;
use Carbon\CarbonImmutable;

beforeEach(function (): void {
    fakeProxmox();
    CarbonImmutable::setTestNow('2026-12-07 12:00:00');

    [$this->owner, $this->node, $this->server] = createServerModel();
    $this->server->update(['backup_count_limit' => 10]);
    $this->base = "/api/client/v1/servers/{$this->server->uuid}";
});

afterEach(fn () => CarbonImmutable::setTestNow());

function scheduleBody(array $overrides = []): array
{
    return [
        'name' => 'Nightly',
        'frequency' => 'daily',
        'time' => '03:00',
        'keep' => 3,
        'mode' => 'snapshot',
        'compression_type' => 'zstd',
        ...$overrides,
    ];
}

describe('client schedules', function (): void {
    it('lists the server schedules after the policies that cover it', function (): void {
        BackupSchedule::factory()->for($this->server)->create(['name' => 'Nightly', 'keep' => 2]);
        BackupPolicy::factory()->create(['name' => 'Panel safety net', 'keep' => 3]);
        BackupPolicy::factory()->create(['name' => 'Paused', 'is_enabled' => false]);
        BackupPolicy::factory()->forTags(['elsewhere'])->create(['name' => 'Elsewhere']);
        Backup::factory()->for($this->server)->create(['storage_id' => $this->server->storage_id]);

        $this->actingAs($this->owner)->getJson("{$this->base}/backup-schedules")
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Panel safety net')
            ->assertJsonPath('data.0.kind', 'policy')
            ->assertJsonPath('data.0.can_change', false)
            ->assertJsonPath('data.1.name', 'Nightly')
            ->assertJsonPath('data.1.kind', 'schedule')
            ->assertJsonPath('data.1.next_run_at', '2026-12-08T03:00:00+00:00')
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.limit', 10)
            // 2 + 3 kept by the schedule and the policy, and the manual backup.
            ->assertJsonPath('meta.committed', 6)
            ->assertJsonPath('meta.can_manage', true);
    });

    it('counts the backups each row has made, for a meter that agrees with saving', function (): void {
        $paused = BackupSchedule::factory()->for($this->server)->create(['name' => 'Paused', 'keep' => 5, 'is_enabled' => false]);
        $policy = BackupPolicy::factory()->create(['name' => 'Floor', 'keep' => 3]);
        $at = ['storage_id' => $this->server->storage_id];
        Backup::factory()->for($this->server)->count(2)->create([...$at, 'backup_schedule_id' => $paused->id]);
        Backup::factory()->for($this->server)->create([...$at, 'backup_policy_id' => $policy->id]);

        $this->actingAs($this->owner)->getJson("{$this->base}/backup-schedules")
            ->assertJsonPath('data.0.existing', 1)
            ->assertJsonPath('data.1.existing', 2)
            // 3 kept by the policy, and the 2 the paused schedule left. Turning that one on takes
            // 5 instead of those 2.
            ->assertJsonPath('meta.committed', 5);
        expect((new ServerBackupSchedules($this->server))->committed($paused))->toBe(3);
    });

    it('offers no compression when the backups go to a backup server', function (): void {
        $this->server->node->storages()->sync(Storage::factory()->create(['pve_type' => 'pbs', 'pve_content' => 'backup']));
        $this->actingAs($this->owner);

        $this->getJson("{$this->base}/backup-schedules")->assertJsonPath('meta.can_compress', false);
        $this->getJson("{$this->base}/backups")->assertJsonPath('meta.can_compress', false);
    });

    it('creates a weekly schedule and audits it', function (): void {
        $this->actingAs($this->owner)
            ->postJson("{$this->base}/backup-schedules", scheduleBody([
                'frequency' => 'weekly',
                'weekdays' => [6, 1],
                'time' => '04:30',
            ]))
            ->assertCreated()
            ->assertJsonPath('data.weekdays', [1, 6])
            ->assertJsonPath('data.next_run_at', '2026-12-12T04:30:00+00:00');

        expect(AuditLog::query()->where('event', AuditEvent::SERVER_BACKUP_SCHEDULE_CREATED->value)->exists())->toBeTrue();
    });

    it('refuses a cadence with nothing to run on', function (array $body, string $field): void {
        $this->actingAs($this->owner)
            ->postJson("{$this->base}/backup-schedules", scheduleBody($body))
            ->assertUnprocessable()
            ->assertJsonValidationErrors($field);
    })->with([
        'weekly with no days' => [['frequency' => 'weekly', 'weekdays' => []], 'weekdays'],
        'monthly with no day' => [['frequency' => 'monthly'], 'day_of_month'],
        'monthly on the 30th' => [['frequency' => 'monthly', 'day_of_month' => 30], 'day_of_month'],
        'a time past midnight' => [['time' => '24:00'], 'time'],
    ]);

    it('keeps a schedule within the slots the server has left', function (): void {
        BackupPolicy::factory()->create(['keep' => 4]);
        BackupSchedule::factory()->for($this->server)->create(['keep' => 4]);

        $this->actingAs($this->owner)
            ->postJson("{$this->base}/backup-schedules", scheduleBody(['keep' => 3]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['keep' => 'This server has 2 backup slots left to keep these in.']);

        $this->actingAs($this->owner)
            ->postJson("{$this->base}/backup-schedules", scheduleBody(['keep' => 2]))
            ->assertCreated();
    });

    it('lets a schedule be renamed on a server already past its limit', function (): void {
        $schedule = BackupSchedule::factory()->for($this->server)->create(['keep' => 8]);
        $this->server->update(['backup_count_limit' => 2]);

        $this->actingAs($this->owner)
            ->putJson("{$this->base}/backup-schedules/{$schedule->uuid}", ['name' => 'Renamed'])
            ->assertOk()
            ->assertJsonPath('data.name', 'Renamed');

        $this->actingAs($this->owner)
            ->putJson("{$this->base}/backup-schedules/{$schedule->uuid}", ['keep' => 9])
            ->assertJsonValidationErrors('keep');
    });

    it('refuses part of a cadence instead of ignoring it', function (array $part): void {
        $schedule = BackupSchedule::factory()->for($this->server)->create();

        $this->actingAs($this->owner)
            ->putJson("{$this->base}/backup-schedules/{$schedule->uuid}", $part)
            ->assertJsonValidationErrorFor('frequency');
    })->with([
        'a time' => [['time' => '04:00']],
        'weekdays' => [['weekdays' => [1, 3]]],
        'a day of the month' => [['day_of_month' => 5]],
    ]);

    it('switches a schedule off and on from its row', function (): void {
        $schedule = BackupSchedule::factory()->for($this->server)->create();

        $this->actingAs($this->owner)
            ->putJson("{$this->base}/backup-schedules/{$schedule->uuid}", ['is_enabled' => false])
            ->assertOk()
            ->assertJsonPath('data.is_enabled', false)
            ->assertJsonPath('data.next_run_at', null);

        expect($schedule->fresh()->is_enabled)->toBeFalse()
            ->and($schedule->fresh()->time)->toBe('03:00');
    });

    it('deletes a schedule and keeps the backups it took', function (): void {
        $schedule = BackupSchedule::factory()->for($this->server)->create();
        $backup = Backup::factory()->for($this->server)->create([
            'storage_id' => $this->server->storage_id,
            'backup_schedule_id' => $schedule->id,
            'trigger' => 'schedule',
        ]);

        $this->actingAs($this->owner)
            ->deleteJson("{$this->base}/backup-schedules/{$schedule->uuid}")
            ->assertNoContent();

        expect(BackupSchedule::query()->count())->toBe(0)
            ->and($backup->fresh()->backup_schedule_id)->toBeNull()
            ->and($backup->fresh()->trigger->value)->toBe('schedule');
    });

    it('does not reach another server schedule through this server', function (): void {
        [, , $other] = createServerModel();
        $theirs = BackupSchedule::factory()->for($other)->create();

        $this->actingAs($this->owner)
            ->deleteJson("{$this->base}/backup-schedules/{$theirs->uuid}")
            ->assertNotFound();
    });

    it('lets a sub-user who can only list backups read schedules but not change them', function (): void {
        $schedule = BackupSchedule::factory()->for($this->server)->create();
        $reader = subuser($this->server, [ServerPermission::BACKUP_READ]);

        $this->actingAs($reader)->getJson("{$this->base}/backup-schedules")
            ->assertOk()
            ->assertJsonPath('meta.can_manage', false);
        $this->actingAs($reader)->postJson("{$this->base}/backup-schedules", scheduleBody())->assertForbidden();
        $this->actingAs($reader)->putJson("{$this->base}/backup-schedules/{$schedule->uuid}", ['is_enabled' => false])->assertForbidden();
        $this->actingAs($reader)->deleteJson("{$this->base}/backup-schedules/{$schedule->uuid}")->assertForbidden();
    });
});

describe('client changes to a policy', function (): void {
    it('changes the timing when the admin allows it, and resets it', function (): void {
        $policy = BackupPolicy::factory()->create(['clients_can_change' => true, 'keep' => 3]);

        $this->actingAs($this->owner)
            ->putJson("{$this->base}/backup-policies/{$policy->uuid}", [
                'frequency' => 'monthly',
                'day_of_month' => 15,
                'time' => '05:00',
                'keep' => 2,
            ])
            ->assertOk()
            ->assertJsonPath('data.is_changed', true)
            ->assertJsonPath('data.keep', 2)
            ->assertJsonPath('data.next_run_at', '2026-12-15T05:00:00+00:00');

        $this->actingAs($this->owner)
            ->postJson("{$this->base}/backup-policies/{$policy->uuid}/reset")
            ->assertOk()
            ->assertJsonPath('data.is_changed', false)
            ->assertJsonPath('data.keep', 3)
            ->assertJsonPath('data.time', '02:00');

        expect(BackupPolicyOverride::query()->count())->toBe(0);
    });

    it('turns it off when the admin allows it', function (): void {
        $policy = BackupPolicy::factory()->create(['clients_can_disable' => true]);

        $this->actingAs($this->owner)
            ->putJson("{$this->base}/backup-policies/{$policy->uuid}", ['is_enabled' => false])
            ->assertOk()
            ->assertJsonPath('data.is_enabled', false)
            ->assertJsonPath('data.next_run_at', null);
    });

    it('refuses what the admin did not allow, even to the owner', function (array $body): void {
        $policy = BackupPolicy::factory()->create();

        $this->actingAs($this->owner)
            ->putJson("{$this->base}/backup-policies/{$policy->uuid}", $body)
            ->assertForbidden();

        expect(BackupPolicyOverride::query()->count())->toBe(0);
    })->with([
        'changing the timing' => [['frequency' => 'daily', 'time' => '05:00', 'keep' => 1]],
        'turning it off' => [['is_enabled' => false]],
    ]);

    it('hides a policy that does not cover the server', function (): void {
        $this->node->update(['tags' => ['fra']]);
        $policy = BackupPolicy::factory()->forTags(['fra', 'nvme'])->create(['clients_can_disable' => true]);

        $this->actingAs($this->owner)
            ->putJson("{$this->base}/backup-policies/{$policy->uuid}", ['is_enabled' => false])
            ->assertNotFound();
    });
});

describe('admin policies', function (): void {
    it('creates a panel-wide policy', function (): void {
        $this->actingAs(admin())
            ->postJson('/api/admin/backup-policies', [
                ...scheduleBody(['name' => 'Safety net', 'keep' => 7]),
                'applies_to_all_nodes' => true,
                'clients_can_change' => true,
                'clients_can_disable' => false,
            ])
            ->assertCreated()
            ->assertJsonPath('data.applies_to_all_nodes', true)
            ->assertJsonPath('data.server_count', 1)
            ->assertJsonPath('data.clients_can_change', true)
            ->assertJsonPath('data.last_run', null);

        expect(AuditLog::query()->where('event', AuditEvent::ADMIN_BACKUP_POLICY_CREATED->value)->exists())->toBeTrue();
    });

    it('needs tags for a tagged policy, and lists it on the nodes carrying all of them', function (): void {
        $this->actingAs(admin())
            ->postJson('/api/admin/backup-policies', [...scheduleBody(), 'applies_to_all_nodes' => false])
            ->assertJsonValidationErrors('node_tags');
        $this->actingAs(admin())
            ->postJson('/api/admin/backup-policies', [
                ...scheduleBody(),
                'applies_to_all_nodes' => false,
                'node_tags' => ['not a tag'],
            ])
            ->assertJsonValidationErrors('node_tags.0');

        $this->node->update(['tags' => ['fra', 'nvme']]);
        $fraOnly = Node::factory()->create(['tags' => ['fra']]);

        $this->actingAs(admin())
            ->postJson('/api/admin/backup-policies', [
                ...scheduleBody(['name' => 'Frankfurt NVMe']),
                'applies_to_all_nodes' => false,
                'node_tags' => ['NVMe ', 'fra', 'fra'],
            ])
            ->assertCreated()
            ->assertJsonPath('data.node_tags', ['fra', 'nvme'])
            ->assertJsonPath('data.server_count', 1);
        BackupPolicy::factory()->create(['name' => 'Everywhere']);

        $this->actingAs(admin())->getJson("/api/admin/backup-policies?filter[node_id]={$this->node->id}")
            ->assertJsonCount(2, 'data');
        $this->actingAs(admin())->getJson("/api/admin/backup-policies?filter[node_id]={$fraOnly->id}")
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Everywhere');
    });

    it('covers tagged servers, on any node', function (): void {
        $policy = BackupPolicy::factory()->forServerTags(['managed'])->create();

        expect($policy->serversInScope()->count())->toBe(0)
            ->and($policy->covers($this->server))->toBeFalse()
            ->and((new ServerBackupSchedules($this->server))->policies())->toHaveCount(0);

        $this->server->update(['tags' => ['managed', 'vip']]);

        expect($policy->serversInScope()->count())->toBe(1)
            ->and($policy->covers($this->server))->toBeTrue()
            ->and((new ServerBackupSchedules($this->server))->policies())->toHaveCount(1);

        $this->actingAs(admin())
            ->putJson("/api/admin/backup-policies/{$policy->uuid}", ['applies_to_all_nodes' => false, 'node_tags' => ['fra']])
            ->assertOk()
            ->assertJsonPath('data.node_tags', ['fra'])
            ->assertJsonPath('data.server_tags', []);
    });

    it('drops a policy\'s tags when it is made panel-wide', function (): void {
        $policy = BackupPolicy::factory()->forTags(['fra'])->create();

        $this->actingAs(admin())
            ->putJson("/api/admin/backup-policies/{$policy->uuid}", ['applies_to_all_nodes' => true])
            ->assertOk()
            ->assertJsonPath('data.applies_to_all_nodes', true)
            ->assertJsonPath('data.node_tags', []);

        expect($policy->fresh()->node_tags)->toBe([]);
    });

    it('switches a policy off from its row without touching the rest', function (): void {
        $policy = BackupPolicy::factory()->create(['time' => '06:00']);

        $this->actingAs(admin())
            ->putJson("/api/admin/backup-policies/{$policy->uuid}", ['is_enabled' => false])
            ->assertOk()
            ->assertJsonPath('data.is_enabled', false)
            ->assertJsonPath('data.time', '06:00');

        $tagged = BackupPolicy::factory()->forTags(['fra'])->create();

        $this->actingAs(admin())
            ->putJson("/api/admin/backup-policies/{$tagged->uuid}", ['is_enabled' => false])
            ->assertOk()
            ->assertJsonPath('data.node_tags', ['fra']);
    });

    it('counts how the last run went', function (): void {
        $policy = BackupPolicy::factory()->create();
        $policy->forceFill(['last_run_at' => '2026-12-07 02:00:00'])->save();
        $make = fn (array $attributes) => Backup::factory()->for($this->server)->create([
            'storage_id' => $this->server->storage_id,
            'backup_policy_id' => $policy->id,
            'trigger' => 'policy',
            'scheduled_for' => '2026-12-07 02:00:00',
            ...$attributes,
        ]);
        $make(['error_code' => null]);
        $make(['error_code' => 'limit_reached']);
        $make(['completed_at' => null, 'error_code' => null]);
        $make(['scheduled_for' => '2026-12-06 02:00:00', 'error_code' => 'other']);

        $this->actingAs(admin())->getJson("/api/admin/backup-policies/{$policy->uuid}")
            ->assertJsonPath('data.last_run.total', 3)
            ->assertJsonPath('data.last_run.failed', 1)
            ->assertJsonPath('data.last_run.running', 1);
    });

    it('restarts stale client times when changing is allowed again', function (): void {
        $policy = BackupPolicy::factory()->create(['clients_can_change' => false]);
        $override = BackupPolicyOverride::create([
            'backup_policy_id' => $policy->id,
            'server_id' => $this->server->id,
            'frequency' => 'daily',
            'time' => '05:00',
            'keep' => 1,
        ]);
        $override->forceFill(['next_run_at' => '2026-11-01 05:00:00'])->save();

        $this->actingAs(admin())
            ->putJson("/api/admin/backup-policies/{$policy->uuid}", ['clients_can_change' => true])
            ->assertOk();

        expect($override->fresh()->next_run_at->toDateTimeString())->toBe('2026-12-08 05:00:00');
    });

    it('deletes a policy and keeps its backups', function (): void {
        $policy = BackupPolicy::factory()->create();
        $backup = Backup::factory()->for($this->server)->create([
            'storage_id' => $this->server->storage_id,
            'backup_policy_id' => $policy->id,
            'trigger' => 'policy',
        ]);

        $this->actingAs(admin())->deleteJson("/api/admin/backup-policies/{$policy->uuid}")->assertNoContent();

        expect($backup->fresh()->backup_policy_id)->toBeNull();
    });

    it('lets an operator who can read servers list policies but not change them', function (): void {
        $reader = operator([AdminPermission::SERVERS_READ]);

        $this->actingAs($reader)->getJson('/api/admin/backup-policies')->assertOk();
        $this->actingAs($reader)
            ->postJson('/api/admin/backup-policies', [...scheduleBody(), 'applies_to_all_nodes' => true])
            ->assertForbidden();
    });

    it('keeps clients away', function (): void {
        $this->actingAs($this->owner)->getJson('/api/admin/backup-policies')->assertForbidden();
    });
});
