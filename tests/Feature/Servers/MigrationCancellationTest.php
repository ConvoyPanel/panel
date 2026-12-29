<?php

use App\Data\Server\Deployments\DeploymentData;
use App\Enums\Node\ConnectionErrorCode;
use App\Enums\Server\DeploymentStatus;
use App\Enums\Server\DeploymentType;
use App\Enums\Server\MigrationDisposition;
use App\Enums\Server\ProgressMode;
use App\Enums\Server\ServerFlagReason;
use App\Enums\Server\ServerLifecycle;
use App\Exceptions\Service\Server\MigrationCanceledException;
use App\Jobs\Middleware\GiveUpOnFailure;
use App\Jobs\Middleware\StopWithMigration;
use App\Jobs\Server\CommitServerMigrationJob;
use App\Jobs\Server\ExportGuestJob;
use App\Jobs\Server\FinishMigrationJob;
use App\Jobs\Server\MigrateVmJob;
use App\Jobs\Server\RestartSourceGuestJob;
use App\Jobs\Server\StartMigratedGuestJob;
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
use Illuminate\Queue\CallQueuedClosure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/*
 * A migration that is canceled, one that waits for a node, and one whose jobs
 * are gone.
 */

beforeEach(function (): void {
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
    (new StopWithMigration)->handle($job, function () use (&$ran): void {
        $ran = true;
    });

    return $ran;
}

it('ends the chain at its next job, but not while Proxmox is at the guest', function (): void {
    ($this->transfer)();
    $this->deployment->forceFill(['context->cancel_requested' => true])->save();

    $stopping = (new StopVmJob(($this->step)('stop-vm', ['task_upid' => 'UPID:stop'])))->withFakeQueueInteractions();
    $export = (new ExportGuestJob(($this->step)('export-guest'), 1))->withFakeQueueInteractions();

    expect(reaches($stopping))->toBeTrue()
        ->and(reaches($export))->toBeFalse();
    $export->assertFailedWith(MigrationCanceledException::class);
});

it("can't be canceled once the old VM is being deleted", function (): void {
    ($this->transfer)(['source_destroy_requested_at' => now()]);

    $this->actingAs(admin())->deleteJson($this->url)
        ->assertConflict()
        ->assertJsonPath('code', 'migration_past_cancel');

    expect($this->deployment->fresh()->isCancelRequested())->toBeFalse();
});

it('has nothing to cancel on a server that is not being migrated', function (): void {
    $this->deployment->update(['status' => DeploymentStatus::COMPLETED]);

    $this->actingAs(admin())->deleteJson($this->url)
        ->assertConflict()
        ->assertJsonPath('code', 'no_running_migration');
});

it("stops Proxmox's own migration task, and lets the job that follows it see that", function (): void {
    Http::fake(['*' => Http::response(['data' => null])]);
    $step = ($this->step)('migrate-vm', ['task_upid' => 'UPID:migrate']);
    DeploymentPulse::beat($this->deployment->id);

    $this->actingAs(admin())->deleteJson($this->url)->assertNoContent();

    Http::assertSent(fn (Request $request) => $request->method() === 'DELETE' && str_contains($request->url(), '/tasks/'));
    Queue::assertNotPushed(UndoLostMigrationJob::class);

    expect(reaches((new MigrateVmJob($step->fresh(), 1, true))->withFakeQueueInteractions()))->toBeTrue();
});

it('keeps a job that turns up late from going on with a move that is over', function (): void {
    $this->deployment->update(['status' => DeploymentStatus::FAILED]);

    $job = (new ExportGuestJob(($this->step)('export-guest'), 1))->withFakeQueueInteractions();
    $job->chain([new ExportGuestJob(($this->step)('install-guest'), 1)]);

    expect(reaches($job))->toBeFalse()->and($job->chained)->toBe([]);
    $job->assertNotFailed();
});

it("says which node a step waits for, and leaves the node's name out for customers", function (): void {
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

it('undoes a migration that has no job anymore, once it is sure', function (): void {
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

it('finishes a lost migration on its destination when the old VM may be gone', function (): void {
    $destroy = ($this->step)('destroy-source');
    ($this->step)('rebind-network', ['status' => DeploymentStatus::PENDING]);
    $start = ($this->step)('start-vm', ['status' => DeploymentStatus::PENDING]);
    $transfer = ($this->transfer)([
        'disposition' => MigrationDisposition::Preserve,
        'verified_at' => now(),
        'source_destroy_requested_at' => now(),
    ]);

    // Also once it counts as stuck, which marks other deployments as failed.
    $this->travel(2)->days();
    $this->artisan('maintenance:prune-deployments')->assertSuccessful();

    expect($this->server->fresh()->lifecycle)->toBe(ServerLifecycle::MIGRATING)
        ->and($this->deployment->fresh()->status)->toBe(DeploymentStatus::RUNNING);
    Queue::assertPushed(FinishMigrationJob::class, 1);
    Queue::assertNotPushed(RestartSourceGuestJob::class);

    app()->call([new FinishMigrationJob($transfer->deployment_id), 'handle']);

    expect($destroy->fresh())
        ->status->toBe(DeploymentStatus::FAILED)
        ->error_message->toContain("Couldn't confirm that {$this->server->node->name} deleted VMID {$this->server->vmid}")
        ->and($this->server->fresh()->flag_reason)->toBe(ServerFlagReason::MIGRATION_SOURCE_UNCONFIRMED);
    Queue::assertPushedWithChain(CommitServerMigrationJob::class, [StartMigratedGuestJob::class, CallQueuedClosure::class]);

    // Not a second time while that runs.
    Cache::lock('laravel_unique_job:'.FinishMigrationJob::class.":{$transfer->deployment_id}")->forceRelease();
    app(LostMigrationService::class)->undo($this->server->fresh(), $this->deployment->fresh());
    Queue::assertPushed(FinishMigrationJob::class, 1);

    // Lost again after the server was moved over: only the start is left.
    Queue::fake();
    $this->deployment->steps()->where('name', 'rebind-network')->update(['status' => DeploymentStatus::COMPLETED]);
    $start->update(['status' => DeploymentStatus::RUNNING]);
    app()->call([new FinishMigrationJob($transfer->deployment_id), 'handle']);
    Queue::assertNotPushed(CommitServerMigrationJob::class);
    Queue::assertPushedWithChain(StartMigratedGuestJob::class, [CallQueuedClosure::class]);
});

it('waits for a migration Proxmox still runs, and restarts a guest that was stopped for one that failed', function (): void {
    $status = 'running';
    Http::fake(['*/tasks/*/status' => function () use (&$status) {
        return Http::response(taskStatusFixture($status === 'running' ? ['status' => 'running', 'exitstatus' => null] : ['exitstatus' => 'aborted']));
    }]);
    ($this->step)('stop-vm', ['status' => DeploymentStatus::COMPLETED]);
    ($this->step)('migrate-vm', ['task_upid' => 'UPID:migrate']);

    $run = function (): void {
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

it('finishes a lost migration that Proxmox was done with on its new node', function (DeploymentStatus $migrate): void {
    Http::fake(['*/tasks/*/status' => Http::response(taskStatusFixture())]);
    ($this->step)('stop-vm', ['status' => DeploymentStatus::COMPLETED]);
    $step = ($this->step)('migrate-vm', ['task_upid' => 'UPID:migrate', 'status' => $migrate]);
    ($this->step)('rebind-network', ['status' => DeploymentStatus::PENDING]);
    ($this->step)('start-vm', ['status' => DeploymentStatus::PENDING]);
    $target = Node::factory()->create();
    $this->deployment->update(['context' => ['move' => [
        'node_id' => $target->id,
        'interface_id' => null,
        'disposition' => 'preserve',
        'storage_map' => [],
        'addresses' => [],
        'changes_network' => false,
    ]]]);

    app(LostMigrationService::class)->undo($this->server, $this->deployment->fresh());

    expect($step->fresh()->status)->toBe(DeploymentStatus::COMPLETED)
        ->and($this->server->fresh()->lifecycle)->toBe(ServerLifecycle::MIGRATING);
    Queue::assertNotPushed(RestartSourceGuestJob::class);
    Queue::assertPushed(FinishMigrationJob::class, 1);

    app()->call([new FinishMigrationJob($this->deployment->id), 'handle']);
    Queue::assertPushedWithChain(CommitServerMigrationJob::class, [StartMigratedGuestJob::class, CallQueuedClosure::class]);
    Queue::assertPushed(CommitServerMigrationJob::class, fn (CommitServerMigrationJob $job) => $job->targetNodeId === $target->id);
})->with([
    'and its job had seen that' => DeploymentStatus::COMPLETED,
    'without its job seeing that' => DeploymentStatus::RUNNING,
]);

it('undoes a lost migration at once when an admin cancels it', function (): void {
    ($this->transfer)();

    $this->actingAs(admin())->deleteJson($this->url)->assertNoContent();
    Queue::assertPushed(UndoLostMigrationJob::class, 1);

    (new UndoLostMigrationJob($this->deployment->id))->withFakeQueueInteractions()->handle(app(LostMigrationService::class));

    expect($this->server->fresh()->lifecycle)->toBe(ServerLifecycle::READY);
    Queue::assertPushed(RestartSourceGuestJob::class);
});
