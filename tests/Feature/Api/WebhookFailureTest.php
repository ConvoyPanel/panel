<?php

use App\Actions\Server\BuildServerAction;
use App\Actions\Server\DeleteServerAction;
use App\Actions\Server\MigrateServerAction;
use App\Enums\Server\Backup\BackupTrigger;
use App\Enums\Server\DeploymentStatus;
use App\Enums\Server\DeploymentType;
use App\Enums\Server\ServerLifecycle;
use App\Jobs\Backup\RunScheduledBackupJob;
use App\Jobs\Server\MonitorBackupJob;
use App\Jobs\Server\MonitorBackupRestorationJob;
use App\Jobs\Webhooks\DeliverWebhookJob;
use App\Models\Address;
use App\Models\Backup;
use App\Models\BackupSchedule;
use App\Models\Cluster;
use App\Models\Deployment;
use App\Models\NetworkInterface;
use App\Models\Node;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use App\Support\Jobs\FailingJobs;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Queue\SyncQueue;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;

/*
 * What a webhook says about a failure. The jobs are run by a real worker: Laravel ends the
 * deployment before the job that failed has written why, so an event that is built by hand, or
 * sent for a deployment that already has its failed step, proves nothing.
 */

beforeEach(function (): void {
    [, $this->node, $this->server] = createServerModel();

    Webhook::create([
        'url' => 'https://hooks.example.test/convoy',
        'events' => ['*'],
        'secret' => Webhook::generateSecret(),
    ]);
});

/** Runs the queued jobs as a worker does, and the ones they queue, until none is left. */
function workQueue(): void
{
    $queue = new SyncQueue;
    $queue->setContainer(app());
    $done = [];

    while (($job = collect(Queue::pushedJobs())
        ->flatten(1)
        ->pluck('job')
        ->first(fn (object $job) => ! $job instanceof DeliverWebhookJob && ! in_array($job, $done, true))) !== null) {
        $done[] = $job;
        $payload = (fn () => $this->createPayload($job, 'default'))->call($queue);

        rescue(
            fn () => app('queue.worker')->process('sync', new SyncJob(app(), $payload, 'sync', 'default'), new WorkerOptions(maxTries: 1)),
            report: false,
        );
    }
}

/** What the event said. It was sent once. */
function delivered(string $event): array
{
    return WebhookDelivery::query()->where('event', $event)->sole()->payload['data'];
}

/** A Proxmox task that ended with $exitStatus. */
function endedTask(string $exitStatus): mixed
{
    return Http::response(taskStatusFixture(['exitstatus' => $exitStatus]));
}

function pendingDeployment(DeploymentType $type): Deployment
{
    $image = $type === DeploymentType::INSTALL ? installableImage() : null;

    return test()->server->deployments()->create([
        'type' => $type,
        'status' => DeploymentStatus::PENDING,
        'image_definition_id' => $image?->id,
        'image_version_id' => $image?->versions()->sole()->id,
        'should_start_on_completion' => false,
        'requested_at' => now(),
    ]);
}

function runningRestore(): Deployment
{
    test()->server->update(['lifecycle' => ServerLifecycle::RESTORING_BACKUP]);
    $deployment = pendingDeployment(DeploymentType::RESTORE);
    $deployment->update(['status' => DeploymentStatus::RUNNING, 'started_at' => now(), 'context' => ['backup' => ['uuid' => 'b-1', 'name' => 'Nightly']]]);
    $deployment->addSteps([['name' => 'restore-backup', 'status' => DeploymentStatus::RUNNING, 'task_upid' => 'UPID:restore']]);

    return $deployment;
}

it('says which step of an install failed, and why', function (): void {
    fakeProxmox([
        '*/tasks/*/status' => endedTask('download failed: 404 Not Found'),
        '*/content*' => Http::response(['data' => []]),
        '*/tasks/*/log*' => Http::response(['data' => []]),
    ]);

    app(BuildServerAction::class)->execute(pendingDeployment(DeploymentType::INSTALL), null);
    workQueue();

    expect(delivered('server.install_failed'))
        ->deployment->toMatchArray(['type' => 'install', 'status' => 'failed', 'failed_step' => 'fetch-image'])
        ->deployment->error_code->not->toBeNull()
        ->deployment->error_message->toContain('404 Not Found')
        ->server->lifecycle->toBe('install_failed')
        ->and(delivered('server.installation.failed')['deployment'])->toBe(delivered('server.install_failed')['deployment']);
});

it('says which step of a deletion failed, and why', function (Closure $fakes, string $step, string $code, string $message): void {
    fakeProxmox($fakes());

    app(DeleteServerAction::class)->execute(pendingDeployment(DeploymentType::DELETE));
    workQueue();

    expect(delivered('server.delete_failed'))
        ->deployment->toMatchArray(['type' => 'delete', 'failed_step' => $step, 'error_code' => $code])
        ->deployment->error_message->toContain($message)
        ->server->lifecycle->toBe('deletion_failed');
})->with([
    'Proxmox refused to stop it' => [
        fn () => [
            '*/status/current' => Http::response(['data' => serverStateFixture()]),
            '*/tasks/*/status' => endedTask('VM is locked (backup)'),
        ],
        'stop-vm', 'guest_locked', 'VM is locked (backup)',
    ],
    // Refused before the step has begun: the VM has the server's address and somebody else's UUID.
    "the VM can't be identified" => [
        function () {
            $address = Address::factory()->create(['server_id' => test()->server->id]);

            return ['*/config' => Http::response(serverConfigFixture([
                'smbios1' => 'uuid=99999999-4b5e-48b5-bc59-83a7ce139fbd',
                'ipconfig0' => "ip={$address->ip}/24",
            ]))];
        },
        'stop-vm', 'guest_not_recognized', '',
    ],
]);

it('says which step of a move failed, and why', function (): void {
    $cluster = Cluster::factory()->create();
    $target = Node::factory()->create(['name' => 'pve2', 'cluster_id' => $cluster->id]);
    $target->storages()->attach($this->server->storage);
    $this->node->update(['cluster_id' => $cluster->id]);
    $this->server->update(['network_interface_id' => NetworkInterface::create(['node_id' => $this->node->id, 'name' => 'vmbr0'])->id]);
    NetworkInterface::create(['node_id' => $target->id, 'name' => 'vmbr0']);

    Http::fake([
        '*/qemu/*/migrate*' => fn (Request $request) => Http::response($request->method() === 'POST'
            ? ['data' => 'UPID:migrate']
            : migratePreconditions(['allowed_nodes' => [$target->name]])),
        '*/tasks/*/status' => endedTask('storage migration failed: no space left on device'),
        ...answeringNode(),
        '*' => Http::response(['data' => 'dummy-upid']),
    ]);

    app(MigrateServerAction::class)->execute($this->server->refresh(), $target, false);
    workQueue();

    expect(delivered('server.move_failed'))
        ->deployment->toMatchArray(['type' => 'migrate', 'failed_step' => 'migrate-vm', 'error_code' => 'storage_full'])
        ->deployment->error_message->toContain('no space left on device')
        ->server->lifecycle->toBe('migration_failed')
        ->node->id->toBe($this->node->id);
});

it('says why a restore failed', function (): void {
    fakeProxmox(['*/tasks/*/status' => endedTask('VM is locked (backup)')]);
    $deployment = runningRestore();

    MonitorBackupRestorationJob::dispatch($this->server, 'UPID:restore');
    workQueue();

    expect($deployment->fresh()->status)->toBe(DeploymentStatus::FAILED)
        ->and(delivered('backup.restore_failed'))
        ->deployment->toMatchArray(['failed_step' => 'restore-backup', 'error_code' => 'guest_locked'])
        ->deployment->error_message->toContain('VM is locked (backup)')
        ->backup->toBe(['uuid' => 'b-1', 'name' => 'Nightly'])
        ->server->lifecycle->toBe('ready');
});

it('says so when a restore never reported back', function (): void {
    runningRestore()->update(['started_at' => now()->subDays(2)]);

    $this->artisan('maintenance:prune-deployments', ['--stuck-age' => 1440])->assertSuccessful();

    expect(delivered('backup.restore_failed'))
        ->deployment->toMatchArray(['failed_step' => 'restore-backup', 'error_code' => 'timeout'])
        ->server->lifecycle->toBe('ready');
});

it('says so when a move never reported back', function (): void {
    $this->server->update(['lifecycle' => ServerLifecycle::MIGRATING]);
    $deployment = pendingDeployment(DeploymentType::MIGRATE);
    $deployment->addSteps([['name' => 'migrate-vm', 'status' => DeploymentStatus::RUNNING]]);
    $deployment->update(['status' => DeploymentStatus::RUNNING, 'started_at' => now()->subDays(2)]);

    $this->artisan('maintenance:prune-deployments', ['--stuck-age' => 1440])->assertSuccessful();

    expect(delivered('server.move_failed'))
        ->deployment->toMatchArray(['failed_step' => 'migrate-vm', 'error_code' => 'timeout'])
        ->server->lifecycle->toBe('migration_failed');
});

it('says why a backup failed', function (): void {
    Sleep::fake();
    fakeProxmox(['*/tasks/*/status' => endedTask('no space left on device'), '*/tasks/*/log*' => Http::response(['data' => []])]);
    $backup = Backup::factory()->for($this->server)->create(['storage_id' => $this->server->storage_id, 'completed_at' => null]);

    MonitorBackupJob::dispatch($backup, 'UPID:backup');
    workQueue();

    expect(delivered('backup.failed')['backup'])
        ->toMatchArray(['uuid' => $backup->uuid, 'error_code' => $backup->fresh()->error_code->value])
        ->error_message->toContain('no space left on device')
        ->and(delivered('server.backup.failed')['backup'])->toBe(delivered('backup.failed')['backup']);
});

it('says so when a backup never reported back', function (): void {
    fakeProxmox();
    Backup::factory()->for($this->server)->create(['storage_id' => $this->server->storage_id, 'completed_at' => null])
        ->forceFill(['created_at' => now()->subDay()])->save();

    $this->artisan('maintenance:prune-backups', ['--prune-age' => 360])->assertSuccessful();

    expect(delivered('backup.failed')['backup'])->toMatchArray(['error_code' => 'timeout'])->error_message->not->toBeEmpty();
});

it('says why a scheduled backup never started', function (): void {
    fakeProxmox();
    $this->server->update(['backup_count_limit' => 1]);
    Backup::factory()->for($this->server)->create(['storage_id' => $this->server->storage_id, 'is_locked' => true, 'completed_at' => now()]);
    $schedule = BackupSchedule::factory()->for($this->server)->create(['time' => '03:00']);

    RunScheduledBackupJob::dispatch($this->server, BackupTrigger::SCHEDULE, $schedule->id, CarbonImmutable::now());
    workQueue();

    expect(delivered('backup.failed')['backup'])->toMatchArray(['error_code' => 'limit_reached'])->error_message->not->toBeEmpty();
});

it("doesn't report a backup that was found on a storage", function (): void {
    Backup::factory()->for($this->server)->create(['completed_at' => now()]);

    expect(WebhookDelivery::query()->exists())->toBeFalse();
});

it('sends right away when no job is failing, also after one did', function (): void {
    $jobs = app(FailingJobs::class);
    $sent = [];
    $job = new SyncJob(app(), '{}', 'sync', 'default');

    event(new JobProcessing('sync', $job));
    $jobs->whenExplained(function () use (&$sent): void {
        $sent[] = 'running';
    });
    $job->markAsFailed();
    $jobs->whenExplained(function () use (&$sent): void {
        $sent[] = 'failing';
    });
    $before = $sent;
    event(new JobFailed('sync', $job, new RuntimeException));
    $jobs->whenExplained(function () use (&$sent): void {
        $sent[] = 'failed';
    });

    expect($before)->toBe(['running'])->and($sent)->toBe(['running', 'failing', 'failed']);
});
