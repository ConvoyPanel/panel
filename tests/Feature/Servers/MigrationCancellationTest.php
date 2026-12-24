<?php

use App\Data\Server\Deployments\DeploymentData;
use App\Enums\Node\ConnectionErrorCode;
use App\Enums\Server\DeploymentStatus;
use App\Enums\Server\DeploymentType;
use App\Enums\Server\ProgressMode;
use App\Enums\Server\ServerLifecycle;
use App\Exceptions\Service\Server\MigrationCanceledException;
use App\Jobs\Middleware\GiveUpOnFailure;
use App\Jobs\Middleware\StopWithMigration;
use App\Jobs\Server\ExportGuestJob;
use App\Jobs\Server\MigrateVmJob;
use App\Jobs\Server\RestartSourceGuestJob;
use App\Jobs\Server\StopVmJob;
use App\Jobs\Server\UndoLostMigrationJob;
use App\Models\Node;
use App\Models\Server;
use App\Models\ServerMigrationTransfer;
use App\Services\Nodes\NodeReachability;
use App\Services\Servers\LostMigrationService;
use App\Support\Jobs\DeploymentPulse;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/*
 * A migration that is canceled, one that waits for a node, and one whose jobs
 * are gone.
 */

beforeEach(function () {
    Cache::flush();
    Queue::fake();

    $this->server = Server::factory()->create(['lifecycle' => ServerLifecycle::MIGRATING]);
    $this->deployment = $this->server->deployments()->create([
        'type' => DeploymentType::MIGRATE,
        'status' => DeploymentStatus::RUNNING,
        'should_start_on_completion' => false,
        'requested_at' => now(),
        'started_at' => now(),
    ]);
    $this->step = fn (string $name, array $state = []) => tap($this->deployment->addSteps([[
        'name' => $name,
        'status' => DeploymentStatus::RUNNING,
        'progress_mode' => ProgressMode::INDETERMINATE,
    ]])[0])->update($state);
    $this->transfer = fn (array $state = []) => ServerMigrationTransfer::create([
        'deployment_id' => $this->deployment->id,
        'server_id' => $this->server->id,
        'source_node_id' => $this->server->node_id,
        'destination_node_id' => Node::factory()->create(['display_name' => 'us-east'])->id,
        'source_vmid' => $this->server->vmid,
        'destination_vmid' => 900,
        'destination_storage' => 'local-lvm',
        'was_running' => true,
        ...$state,
    ]);
    $this->url = "/api/admin/servers/{$this->server->uuid}/migration";
});

/** Runs a job's middleware, and says whether the job itself got to run. */
function reaches(object $job): bool
{
    $ran = false;
    (new StopWithMigration)->handle($job, function () use (&$ran) {
        $ran = true;
    });

    return $ran;
}

it('ends the chain at its next job, but not while Proxmox is at the guest', function () {
    ($this->transfer)();
    $this->deployment->forceFill(['context->cancel_requested' => true])->save();

    $stopping = (new StopVmJob(($this->step)('stop-vm', ['task_upid' => 'UPID:stop'])))->withFakeQueueInteractions();
    $export = (new ExportGuestJob(($this->step)('export-guest'), 1))->withFakeQueueInteractions();

    expect(reaches($stopping))->toBeTrue()
        ->and(reaches($export))->toBeFalse();
    $export->assertFailedWith(MigrationCanceledException::class);
});

it("can't be canceled once the old VM is being deleted", function () {
    ($this->transfer)(['source_destroy_requested_at' => now()]);

    $this->actingAs(admin())->deleteJson($this->url)
        ->assertConflict()
        ->assertJsonPath('code', 'migration_past_cancel');

    expect($this->deployment->fresh()->isCancelRequested())->toBeFalse();
});

it('has nothing to cancel on a server that is not being migrated', function () {
    $this->deployment->update(['status' => DeploymentStatus::COMPLETED]);

    $this->actingAs(admin())->deleteJson($this->url)
        ->assertConflict()
        ->assertJsonPath('code', 'no_running_migration');
});

it("stops Proxmox's own migration task, and lets the job that follows it see that", function () {
    Http::fake(['*' => Http::response(['data' => null])]);
    $step = ($this->step)('migrate-vm', ['task_upid' => 'UPID:migrate']);
    DeploymentPulse::beat($this->deployment->id);

    $this->actingAs(admin())->deleteJson($this->url)->assertNoContent();

    Http::assertSent(fn (Request $request) => $request->method() === 'DELETE' && str_contains($request->url(), '/tasks/'));
    Queue::assertNotPushed(UndoLostMigrationJob::class);

    expect(reaches((new MigrateVmJob($step->fresh(), 1, true))->withFakeQueueInteractions()))->toBeTrue();
});

it('keeps a job that turns up late from going on with a move that is over', function () {
    $this->deployment->update(['status' => DeploymentStatus::FAILED]);

    $job = (new ExportGuestJob(($this->step)('export-guest'), 1))->withFakeQueueInteractions();
    $job->chain([new ExportGuestJob(($this->step)('install-guest'), 1)]);

    expect(reaches($job))->toBeFalse()->and($job->chained)->toBe([]);
    $job->assertNotFailed();
});

it("says which node a step waits for, and leaves the node's name out for customers", function () {
    $transfer = ($this->transfer)();
    $job = (new ExportGuestJob(($this->step)('export-guest'), $transfer->id))->withFakeQueueInteractions();
    $unanswered = new ConnectionException('cURL error 28: Connection timed out');
    $wait = fn () => DeploymentData::from($this->deployment->fresh()->load('steps'))->include('steps')->toArray()['steps'][0]['wait'];
    $fail = fn (Throwable $failure) => rescue(fn () => (new GiveUpOnFailure(minutes: 10))->handle($job, fn () => throw $failure), report: false);

    $this->actingAs(admin());
    expect($wait())->toBeNull();

    $this->freezeSecond();
    $fail($unanswered);
    app(NodeReachability::class)->markDown($transfer->destinationNode, ConnectionErrorCode::TIMEOUT, 'down');

    expect($wait())->toMatchArray(['node' => 'us-east', 'undone_after_minutes' => 10]);

    $this->actingAs($this->server->user);
    expect($wait())->toMatchArray(['node' => null, 'undone_after_minutes' => 10]);

    // It answers, but with something else to say.
    $fail(new RuntimeException('VM is locked'));
    expect($wait())->toBeNull();
});

it('undoes a migration that has no job anymore, once it is sure', function () {
    ($this->transfer)();
    $this->travel(14)->minutes();
    $this->artisan('maintenance:undo-lost-migrations')->assertSuccessful();
    Queue::assertNothingPushed();

    $this->travel(2)->minutes();
    DeploymentPulse::beat($this->deployment->id);
    $this->artisan('maintenance:undo-lost-migrations')->assertSuccessful();
    Queue::assertNothingPushed();

    Cache::flush();
    $this->artisan('maintenance:undo-lost-migrations')->assertSuccessful();
    Queue::assertPushed(UndoLostMigrationJob::class, 1);

    // The migration's own job may be waiting for its next attempt.
    $job = (new UndoLostMigrationJob($this->deployment->id))->withFakeQueueInteractions();
    $job->handle(app(LostMigrationService::class));
    $job->assertReleased();
    expect($this->server->fresh()->lifecycle)->toBe(ServerLifecycle::MIGRATING);

    $job = (new UndoLostMigrationJob($this->deployment->id))->withFakeQueueInteractions();
    $job->job->attempts = 2;
    $job->handle(app(LostMigrationService::class));

    expect($this->server->fresh()->lifecycle)->toBe(ServerLifecycle::MIGRATION_FAILED)
        ->and($this->deployment->fresh()->status)->toBe(DeploymentStatus::FAILED);
    Queue::assertPushed(RestartSourceGuestJob::class);
});

it('waits for a migration Proxmox still runs, and restarts a guest that was stopped for one that failed', function () {
    $status = 'running';
    Http::fake(['*/tasks/*/status' => function () use (&$status) {
        return Http::response(taskStatusFixture($status === 'running' ? ['status' => 'running', 'exitstatus' => null] : ['exitstatus' => 'aborted']));
    }]);
    ($this->step)('stop-vm', ['status' => DeploymentStatus::COMPLETED]);
    ($this->step)('migrate-vm', ['task_upid' => 'UPID:migrate']);

    $run = function () {
        $job = (new UndoLostMigrationJob($this->deployment->id))->withFakeQueueInteractions();
        $job->job->attempts = 2;
        $job->handle(app(LostMigrationService::class));
    };

    $run();
    expect($this->server->fresh()->lifecycle)->toBe(ServerLifecycle::MIGRATING);

    $status = 'stopped';
    $run();
    expect($this->server->fresh()->lifecycle)->toBe(ServerLifecycle::MIGRATION_FAILED);
    Queue::assertPushed(RestartSourceGuestJob::class);
});

it('undoes a lost migration at once when an admin cancels it', function () {
    ($this->transfer)();

    $this->actingAs(admin())->deleteJson($this->url)->assertNoContent();
    Queue::assertPushed(UndoLostMigrationJob::class, 1);

    (new UndoLostMigrationJob($this->deployment->id))->withFakeQueueInteractions()->handle(app(LostMigrationService::class));

    expect($this->server->fresh()->lifecycle)->toBe(ServerLifecycle::READY);
    Queue::assertPushed(RestartSourceGuestJob::class);
});
