<?php

use App\Enums\Server\Backup\BackupErrorCode;
use App\Enums\Server\Backup\BackupTrigger;
use App\Jobs\Backup\PruneScheduledBackupsJob;
use App\Jobs\Backup\RunScheduledBackupJob;
use App\Jobs\Backup\WaitUntilBackupIsDeletedJob;
use App\Jobs\Server\MonitorBackupJob;
use App\Models\Backup;
use App\Models\BackupPolicy;
use App\Models\BackupPolicyOverride;
use App\Models\BackupSchedule;
use App\Services\Backups\BackupRetentionService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;

beforeEach(function (): void {
    // The task log and storage listing are what MonitorBackupJob reads once a vzdump task ends.
    fakeProxmox([
        '*/tasks/*/log*' => Http::response(['data' => [
            ['n' => 1, 't' => "INFO: creating vzdump archive '/mnt/dump/vzdump-qemu-100-2026_12_07-03_00_00.vma.zst'"],
        ]], 200),
        '*/content?*' => fn (Request $request) => Http::response(['data' => [[
            'volid' => Str::match('#/storage/([^/]+)/content#', $request->url()).':backup/vzdump-qemu-100-2026_12_07-03_00_00.vma.zst',
            'format' => 'vma.zst',
            'size' => 1024,
            'ctime' => 1796612400,
            'vmid' => 100,
        ]]], 200),
    ]);
    CarbonImmutable::setTestNow('2026-12-07 03:00:20');

    [$this->owner, $this->node, $server] = createServerModel();
    // As a worker would load it, with the column defaults the factory leaves out.
    $this->server = $server->fresh();
});

afterEach(fn () => CarbonImmutable::setTestNow());

function deletionsSent(): int
{
    return Http::recorded(fn (Request $request) => $request->method() === 'DELETE')->count();
}

/** A good backup of a schedule from that night. */
function scheduledBackup(BackupSchedule $schedule, string $day, array $attributes = []): Backup
{
    return Backup::factory()->for($schedule->server)->create([
        'storage_id' => $schedule->server->storage_id,
        'backup_schedule_id' => $schedule->id,
        'trigger' => 'schedule',
        'is_locked' => false,
        'file_name' => "vzdump-qemu-100-{$day}.vma.zst",
        'completed_at' => "{$day} 03:05",
        ...$attributes,
    ]);
}

/** Run one queued RunScheduledBackupJob in-process, the way a worker would. */
function runScheduledJob(RunScheduledBackupJob $job): void
{
    app()->call([$job, 'handle']);
}

describe('the minute runner', function (): void {
    it('starts a due schedule and moves it to its next run', function (): void {
        $schedule = BackupSchedule::factory()->for($this->server)->create(['time' => '03:00']);
        $schedule->forceFill(['next_run_at' => '2026-12-07 03:00:00'])->save();

        $this->artisan('backups:run-schedules')->assertSuccessful();

        Queue::assertPushed(RunScheduledBackupJob::class, fn (RunScheduledBackupJob $job) => $job->server->is($this->server)
            && $job->trigger === BackupTrigger::SCHEDULE
            && $job->sourceId === $schedule->id
            && $job->scheduledFor->toDateTimeString() === '2026-12-07 03:00:00');

        expect($schedule->fresh()->next_run_at->toDateTimeString())->toBe('2026-12-08 03:00:00')
            ->and($schedule->fresh()->last_run_at->toDateTimeString())->toBe('2026-12-07 03:00:00');
    });

    it('leaves a schedule that is off, or not yet due', function (): void {
        $off = BackupSchedule::factory()->for($this->server)->create(['is_enabled' => false]);
        $off->forceFill(['next_run_at' => '2026-12-07 03:00:00'])->save();
        BackupSchedule::factory()->for($this->server)->create(['time' => '03:01']);

        $this->artisan('backups:run-schedules')->assertSuccessful();

        Queue::assertNotPushed(RunScheduledBackupJob::class);
    });

    it('runs a missed schedule once, then carries on from now', function (): void {
        $schedule = BackupSchedule::factory()->for($this->server)->create(['time' => '03:00']);
        $schedule->forceFill(['next_run_at' => '2026-12-01 03:00:00'])->save();

        $this->artisan('backups:run-schedules')->assertSuccessful();

        Queue::assertPushed(RunScheduledBackupJob::class, 1);
        expect($schedule->fresh()->next_run_at->toDateTimeString())->toBe('2026-12-08 03:00:00');
    });

    it('does not fire a schedule the moment it is switched back on', function (): void {
        $schedule = BackupSchedule::factory()->for($this->server)->create(['time' => '03:00', 'is_enabled' => false]);
        $schedule->forceFill(['next_run_at' => '2026-12-01 03:00:00'])->save();

        $schedule->update(['is_enabled' => true]);

        expect($schedule->fresh()->next_run_at->toDateTimeString())->toBe('2026-12-08 03:00:00');
    });

    it('runs a panel-wide policy on every server', function (): void {
        [, , $other] = createServerModel();
        $policy = BackupPolicy::factory()->create(['time' => '03:00']);
        $policy->forceFill(['next_run_at' => '2026-12-07 03:00:00'])->save();

        $this->artisan('backups:run-schedules')->assertSuccessful();

        Queue::assertPushed(RunScheduledBackupJob::class, 2);
        Queue::assertPushed(RunScheduledBackupJob::class, fn ($job) => $job->server->is($other)
            && $job->trigger === BackupTrigger::POLICY);
    });

    it('runs a tagged policy only on the nodes carrying every one of its tags', function (): void {
        [, $otherNode, $other] = createServerModel();
        $otherNode->update(['tags' => ['fra', 'nvme']]);
        $this->server->node->update(['tags' => ['fra']]);
        $policy = BackupPolicy::factory()->forTags(['fra', 'nvme'])->create(['time' => '03:00']);
        $policy->forceFill(['next_run_at' => '2026-12-07 03:00:00'])->save();

        $this->artisan('backups:run-schedules')->assertSuccessful();

        Queue::assertPushed(RunScheduledBackupJob::class, 1);
        Queue::assertPushed(RunScheduledBackupJob::class, fn ($job) => $job->server->is($other));
    });

    it('follows a node into a policy when the node is tagged', function (): void {
        $policy = BackupPolicy::factory()->forTags(['fra'])->create(['time' => '03:00']);
        $policy->forceFill(['next_run_at' => '2026-12-07 03:00:00'])->save();

        $this->artisan('backups:run-schedules')->assertSuccessful();
        Queue::assertNothingPushed();

        $this->server->node->update(['tags' => ['fra']]);
        $policy->refresh()->forceFill(['next_run_at' => '2026-12-07 03:00:00'])->save();

        $this->artisan('backups:run-schedules')->assertSuccessful();
        Queue::assertPushed(RunScheduledBackupJob::class, fn ($job) => $job->server->is($this->server));
    });

    it('skips a server whose client turned the policy off, when the admin allows that', function (bool $allowed): void {
        $policy = BackupPolicy::factory()->create(['time' => '03:00', 'clients_can_disable' => $allowed]);
        $policy->forceFill(['next_run_at' => '2026-12-07 03:00:00'])->save();
        BackupPolicyOverride::create([
            'backup_policy_id' => $policy->id,
            'server_id' => $this->server->id,
            'is_enabled' => false,
        ]);

        $this->artisan('backups:run-schedules')->assertSuccessful();

        Queue::assertPushed(RunScheduledBackupJob::class, $allowed ? 0 : 1);
    })->with(['allowed' => true, 'not allowed' => false]);

    it('runs a changed policy on the client clock instead of the policy one', function (): void {
        $policy = BackupPolicy::factory()->create(['time' => '03:00', 'clients_can_change' => true]);
        $policy->forceFill(['next_run_at' => '2026-12-07 03:00:00'])->save();
        $override = BackupPolicyOverride::create([
            'backup_policy_id' => $policy->id,
            'server_id' => $this->server->id,
            'frequency' => 'daily',
            'time' => '05:00',
            'keep' => 2,
        ]);

        $this->artisan('backups:run-schedules')->assertSuccessful();
        Queue::assertNotPushed(RunScheduledBackupJob::class);
        expect($override->fresh()->next_run_at->toDateTimeString())->toBe('2026-12-07 05:00:00');

        CarbonImmutable::setTestNow('2026-12-07 05:00:05');
        $this->artisan('backups:run-schedules')->assertSuccessful();
        Queue::assertPushed(RunScheduledBackupJob::class, fn ($job) => $job->server->is($this->server)
            && $job->sourceId === $policy->id);
    });
});

describe('one server run', function (): void {
    it('takes a backup tagged with its schedule, past the click throttle', function (): void {
        config(['backups.throttles.limit' => 1, 'backups.throttles.period' => 600]);
        Backup::factory()->for($this->server)->create(['storage_id' => $this->server->storage_id, 'is_locked' => false]);
        $schedule = BackupSchedule::factory()->for($this->server)->create(['name' => 'Nightly']);

        runScheduledJob(new RunScheduledBackupJob(
            $this->server,
            BackupTrigger::SCHEDULE,
            $schedule->id,
            CarbonImmutable::parse('2026-12-07 03:00'),
        ));

        $backup = Backup::query()->where('backup_schedule_id', $schedule->id)->sole();
        expect($backup->trigger)->toBe(BackupTrigger::SCHEDULE)
            ->and($backup->name)->toBe('Nightly 2026-12-07 03:00')
            ->and($backup->error_code)->toBeNull();
        Queue::assertPushed(MonitorBackupJob::class);
    });

    it('does nothing for a schedule switched off since it was queued', function (): void {
        $schedule = BackupSchedule::factory()->for($this->server)->create(['is_enabled' => false]);

        runScheduledJob(new RunScheduledBackupJob($this->server, BackupTrigger::SCHEDULE, $schedule->id, CarbonImmutable::now()));

        expect(Backup::query()->count())->toBe(0);
    });

    it('waits while another backup of the server is running', function (): void {
        Backup::factory()->for($this->server)->create([
            'storage_id' => $this->server->storage_id,
            'completed_at' => null,
        ]);
        $schedule = BackupSchedule::factory()->for($this->server)->create();

        runScheduledJob(new RunScheduledBackupJob($this->server, BackupTrigger::SCHEDULE, $schedule->id, CarbonImmutable::now()));

        expect($schedule->backups()->count())->toBe(0);
    });

    it('writes the run off once it has waited too long', function (): void {
        Backup::factory()->for($this->server)->create([
            'storage_id' => $this->server->storage_id,
            'completed_at' => null,
        ]);
        $schedule = BackupSchedule::factory()->for($this->server)->create();

        runScheduledJob(new RunScheduledBackupJob(
            $this->server,
            BackupTrigger::SCHEDULE,
            $schedule->id,
            CarbonImmutable::now()->subMinutes(RunScheduledBackupJob::MAX_WAIT_MINUTES),
        ));

        expect($schedule->backups()->sole()->error_code)->toBe(BackupErrorCode::TIMEOUT);
    });

    it('rotates out its own oldest backup when the server is at its limit', function (): void {
        $this->server->update(['backup_count_limit' => 2]);
        $schedule = BackupSchedule::factory()->for($this->server)->create(['keep' => 2]);
        [$oldest, $newer] = collect(['2026-12-05', '2026-12-06'])->map(fn ($day) => Backup::factory()->for($this->server)->create([
            'storage_id' => $this->server->storage_id,
            'backup_schedule_id' => $schedule->id,
            'trigger' => 'schedule',
            'is_locked' => false,
            'completed_at' => "{$day} 03:05",
        ]));

        runScheduledJob(new RunScheduledBackupJob($this->server, BackupTrigger::SCHEDULE, $schedule->id, CarbonImmutable::now()));

        expect(Backup::query()->find($oldest->id))->toBeNull()
            ->and(Backup::query()->find($newer->id))->not->toBeNull()
            ->and($schedule->backups()->whereNull('completed_at')->count())->toBe(1);
    });

    describe('when Proxmox takes long to delete the oldest backup', function (): void {
        beforeEach(function (): void {
            Sleep::fake();
            $this->deletion = ['status' => 'running', 'exitstatus' => null];
            Http::swap(new Factory);
            fakeProxmox(['*/tasks/*/status' => fn () => Http::response(taskStatusFixture($this->deletion))]);

            $this->server->update(['backup_count_limit' => 2]);
            $this->schedule = BackupSchedule::factory()->for($this->server)->create(['keep' => 2]);
            [$this->oldest, $this->newer] = [scheduledBackup($this->schedule, '2026-12-05'), scheduledBackup($this->schedule, '2026-12-06')];

            $this->run = function () {
                $job = (new RunScheduledBackupJob($this->server, BackupTrigger::SCHEDULE, $this->schedule->id, CarbonImmutable::now()))
                    ->withFakeQueueInteractions();
                runScheduledJob($job);

                return $job;
            };
            $this->followDeletion = function () {
                $job = Queue::pushed(WaitUntilBackupIsDeletedJob::class)->sole()->withFakeQueueInteractions();
                app()->call([$job, 'handle']);

                return $job;
            };

            ($this->run)()->assertReleased(RunScheduledBackupJob::WAIT_SECONDS);
        });

        afterEach(fn () => Sleep::fake(false));

        it('waits for that, and then makes the new one', function (): void {
            // Still at it a minute later, and not asked again.
            ($this->run)()->assertReleased(RunScheduledBackupJob::WAIT_SECONDS);
            expect(deletionsSent())->toBe(1)
                ->and($this->schedule->backups()->count())->toBe(2);

            $this->deletion = ['exitstatus' => 'OK'];
            ($this->followDeletion)();
            ($this->run)()->assertNotReleased();

            expect($this->oldest->fresh())->toBeNull()
                ->and($this->schedule->backups()->failed()->pluck('error_message')->all())->toBe([])
                ->and($this->schedule->backups()->running()->count())->toBe(1);
        });

        it('says that the server is at its limit when Proxmox refuses in the end', function (): void {
            $this->deletion = ['exitstatus' => 'cannot remove protected snapshot'];
            $job = ($this->followDeletion)();
            $job->failed($job->job->failedWith);

            ($this->run)()->assertNotReleased();

            expect(deletionsSent())->toBe(1)
                ->and($this->oldest->fresh())->not->toBeNull()
                ->and($this->schedule->backups()->failed()->sole()->error_code)->toBe(BackupErrorCode::LIMIT_REACHED);
        });

        it('does not wait for a deletion that would not make room', function (): void {
            $this->server->update(['backup_count_limit' => 1]);

            ($this->run)()->assertNotReleased();

            expect($this->schedule->backups()->failed()->sole()->error_code)->toBe(BackupErrorCode::LIMIT_REACHED);
        });
    });

    describe('when the oldest backup is the only good one', function (): void {
        beforeEach(function (): void {
            $this->schedule = BackupSchedule::factory()->for($this->server)->create(['keep' => 1]);
            $this->only = scheduledBackup($this->schedule, '2026-12-06', ['size' => 9 * 1024 ** 3]);
            $this->run = fn () => runScheduledJob(new RunScheduledBackupJob($this->server, BackupTrigger::SCHEDULE, $this->schedule->id, CarbonImmutable::now()));
        });

        it('keeps it until the new one has succeeded', function (array $limits): void {
            $this->server->update($limits);

            ($this->run)();

            $new = $this->schedule->backups()->running()->sole();
            expect($this->only->fresh())->not->toBeNull();

            $new->update(['completed_at' => now(), 'size' => 9 * 1024 ** 3]);
            app(BackupRetentionService::class)->prune($new);

            expect($this->schedule->backups()->pluck('id')->all())->toBe([$new->id]);
        })->with([
            'at the count limit' => [['backup_count_limit' => 1]],
            'at the storage limit' => [['backup_size_limit' => 8 * 1024 ** 3]],
        ]);

        it('still has it when the new one fails, and tries again the next time', function (): void {
            $this->server->update(['backup_count_limit' => 1]);

            ($this->run)();
            $this->schedule->backups()->running()->sole()->update(['completed_at' => now(), 'error_code' => BackupErrorCode::STORAGE_EXCEEDED]);
            ($this->run)();

            expect($this->only->fresh())->not->toBeNull()
                ->and($this->schedule->backups()->running()->count())->toBe(1);
        });

        it('goes no more than one over the limit', function (): void {
            $this->server->update(['backup_count_limit' => 1]);
            Backup::factory()->for($this->server)->create(['storage_id' => $this->server->storage_id]);

            ($this->run)();

            expect($this->only->fresh())->not->toBeNull()
                ->and($this->schedule->backups()->failed()->sole()->error_code)->toBe(BackupErrorCode::LIMIT_REACHED);
        });
    });

    it('keeps its oldest backup when a newer one still uses the space', function (): void {
        $this->server->update(['backup_size_limit' => 10 * 1024 ** 3]);
        $schedule = BackupSchedule::factory()->for($this->server)->create(['keep' => 2]);
        foreach (['05' => 9, '06' => 1] as $day => $added) {
            Backup::factory()->for($this->server)->create([
                'storage_id' => $this->server->storage_id,
                'backup_schedule_id' => $schedule->id,
                'trigger' => 'schedule',
                'is_locked' => false,
                'file_name' => "vm/100/2026-12-{$day}T03:00:00Z",
                'size' => 40 * 1024 ** 3,
                'added_size' => $added * 1024 ** 3,
                'completed_at' => "2026-12-{$day} 03:05",
            ]);
        }

        runScheduledJob(new RunScheduledBackupJob($this->server, BackupTrigger::SCHEDULE, $schedule->id, CarbonImmutable::now()));

        expect($schedule->backups()->whereNull('error_code')->count())->toBe(2)
            ->and($schedule->backups()->whereNotNull('error_code')->sole()->error_code)->toBe(BackupErrorCode::LIMIT_REACHED);
    });

    it('records a refusal when the slots at the limit are not its own', function (): void {
        $this->server->update(['backup_count_limit' => 1]);
        Backup::factory()->for($this->server)->create(['storage_id' => $this->server->storage_id]);
        $schedule = BackupSchedule::factory()->for($this->server)->create(['keep' => 1]);

        runScheduledJob(new RunScheduledBackupJob($this->server, BackupTrigger::SCHEDULE, $schedule->id, CarbonImmutable::now()));

        $failed = $schedule->backups()->sole();
        expect($failed->error_code)->toBe(BackupErrorCode::LIMIT_REACHED)
            ->and($failed->completed_at)->not->toBeNull();
        Queue::assertNotPushed(MonitorBackupJob::class);
    });

    it('skips a server that is suspended', function (): void {
        $this->server->update(['suspended_at' => now()]);
        $schedule = BackupSchedule::factory()->for($this->server)->create();

        runScheduledJob(new RunScheduledBackupJob($this->server, BackupTrigger::SCHEDULE, $schedule->id, CarbonImmutable::now()));

        expect(Backup::query()->count())->toBe(0);
    });

    it('skips a server whose backups are switched off', function (): void {
        $this->server->update(['backup_count_limit' => 0]);
        $policy = BackupPolicy::factory()->create();

        runScheduledJob(new RunScheduledBackupJob($this->server, BackupTrigger::POLICY, $policy->id, CarbonImmutable::now()));

        expect(Backup::query()->count())->toBe(0);
    });

    it('does not run a policy on a server whose node lost the tag', function (): void {
        $policy = BackupPolicy::factory()->forTags(['fra'])->create();
        $this->server->node->update(['tags' => ['nyc']]);

        runScheduledJob(new RunScheduledBackupJob($this->server, BackupTrigger::POLICY, $policy->id, CarbonImmutable::now()));

        expect(Backup::query()->count())->toBe(0);
    });
});

describe('retention', function (): void {
    it('keeps the newest backups of a schedule and drops the rest', function (): void {
        $schedule = BackupSchedule::factory()->for($this->server)->create(['keep' => 2]);
        $make = fn (string $at, array $extra = []) => Backup::factory()->for($this->server)->create([
            'storage_id' => $this->server->storage_id,
            'backup_schedule_id' => $schedule->id,
            'trigger' => 'schedule',
            'is_locked' => false,
            'error_code' => null,
            'completed_at' => $at,
            ...$extra,
        ]);

        $oldest = $make('2026-12-01 03:05');
        $locked = $make('2026-12-02 03:05', ['is_locked' => true]);
        $failed = $make('2026-12-03 03:05', ['error_code' => 'other']);
        $middle = $make('2026-12-04 03:05');
        $newest = $make('2026-12-05 03:05');
        $manual = Backup::factory()->for($this->server)->create([
            'storage_id' => $this->server->storage_id,
            'is_locked' => false,
            'completed_at' => '2026-11-01 00:00',
        ]);

        app(BackupRetentionService::class)->prune($newest);

        expect(Backup::query()->pluck('id')->sort()->values()->all())
            ->toBe(collect([$locked->id, $middle->id, $newest->id, $manual->id])->sort()->values()->all());
    });

    it('deletes the archive of a failed backup along with its record', function (bool $isRefused): void {
        Http::swap(new Factory);
        fakeProxmox(['*/tasks/*/status' => Http::response(taskStatusFixture(['exitstatus' => $isRefused ? 'cannot remove protected snapshot' : 'OK']))]);
        $schedule = BackupSchedule::factory()->for($this->server)->create(['keep' => 2]);
        // From before a backup that took too long was put right once it succeeded.
        $late = scheduledBackup($schedule, '2026-12-05', ['error_code' => BackupErrorCode::TIMEOUT]);
        $failed = scheduledBackup($schedule, '2026-12-04', ['error_code' => BackupErrorCode::OTHER, 'file_name' => null]);

        app(BackupRetentionService::class)->prune(scheduledBackup($schedule, '2026-12-06'));

        expect(deletionsSent())->toBe(1)
            ->and($late->fresh() === null)->toBe(! $isRefused)
            ->and($failed->fresh())->toBeNull();
    })->with(['deleted' => false, 'refused' => true]);

    it('looks for the archive of a backup that nobody saw end', function (): void {
        $schedule = BackupSchedule::factory()->for($this->server)->create(['keep' => 2]);
        $archive = ['volid' => $this->server->storage->name.':backup/vzdump-qemu-100-2026_12_05-03_00_05.vma.zst', 'format' => 'vma.zst', 'size' => 1024, 'ctime' => CarbonImmutable::parse('2026-12-05 03:00:05')->timestamp, 'vmid' => $this->server->vmid];
        Http::swap(new Factory);
        fakeProxmox([
            '*/content?*' => Http::response(['data' => [$archive]]),
            '*/vzdump/extractconfig*' => Http::response(['data' => "smbios1: uuid={$this->server->smbios_uuid}\nscsi0: local:vm-100-disk-0,size=10G\n"]),
        ]);
        $lost = scheduledBackup($schedule, '2026-12-05', ['error_code' => BackupErrorCode::TIMEOUT, 'file_name' => null]);
        $lost->forceFill(['task_upid' => 'UPID:node:backup', 'created_at' => '2026-12-05 03:00:00'])->save();

        app(BackupRetentionService::class)->prune(scheduledBackup($schedule, '2026-12-06'));

        expect(deletionsSent())->toBe(1)->and($lost->fresh())->toBeNull();
    });

    it('uses the client keep count on a changed policy', function (): void {
        $policy = BackupPolicy::factory()->create(['keep' => 5, 'clients_can_change' => true]);
        BackupPolicyOverride::create([
            'backup_policy_id' => $policy->id,
            'server_id' => $this->server->id,
            'frequency' => 'daily',
            'time' => '05:00',
            'keep' => 1,
        ]);
        $backups = collect(['2026-12-01', '2026-12-02'])->map(fn ($day) => Backup::factory()->for($this->server)->create([
            'storage_id' => $this->server->storage_id,
            'backup_policy_id' => $policy->id,
            'trigger' => 'policy',
            'is_locked' => false,
            'completed_at' => "{$day} 05:05",
        ]));

        app(BackupRetentionService::class)->prune($backups->last());

        expect($policy->backups()->pluck('id')->all())->toBe([$backups->last()->id]);
    });

    it('is queued once a scheduled backup finishes, and not for a manual one', function (string $trigger, bool $queued): void {
        $backup = Backup::factory()->for($this->server)->create([
            'storage_id' => $this->server->storage_id,
            'trigger' => $trigger,
            'completed_at' => null,
        ]);

        app()->call([new MonitorBackupJob($backup, 'dummy-upid'), 'handle']);

        expect($backup->fresh()->completed_at)->not->toBeNull();
        $queued
            ? Queue::assertPushed(PruneScheduledBackupsJob::class)
            : Queue::assertNotPushed(PruneScheduledBackupsJob::class);
    })->with([
        'scheduled' => ['schedule', true],
        'manual' => ['manual', false],
    ]);
});
