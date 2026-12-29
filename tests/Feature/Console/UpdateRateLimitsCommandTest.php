<?php

use App\Enums\Node\NodeStatus;
use App\Enums\Server\ServerLifecycle;
use App\Jobs\Node\SyncPortForwardsJob;
use App\Jobs\Node\SyncServerUsagesJob;
use App\Jobs\Server\SyncServerRateLimitJob;
use App\Models\Node;
use App\Support\Jobs\JobQueue;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Queue;

it('fans out a per-server rate-limit job for each server on a node', function (): void {
    Bus::fake();

    [, , $server] = createServerModel();

    $this->artisan('servers:sync-rate-limits')->assertSuccessful();

    Bus::assertBatched(fn ($batch) => $batch->queue() === JobQueue::SYNC && collect($batch->jobs)->flatten()
        ->contains(fn ($job) => $job instanceof SyncServerRateLimitJob
            && $job->server->is($server)));
});

it('leaves out a server that waits for its OS', function (): void {
    Bus::fake();

    [, , $server] = createServerModel();
    $server->update(['lifecycle' => ServerLifecycle::DEFERRED_OS_SELECTION]);

    $this->artisan('servers:sync-rate-limits')->assertSuccessful();

    Bus::assertNothingBatched();
});

it('queues nothing for a node with no servers', function (): void {
    Bus::fake();

    Node::factory()->create();

    $this->artisan('servers:sync-rate-limits')->assertSuccessful();

    Bus::assertNothingBatched();
});

it('queues no scheduled sync for a node that is unreachable', function (): void {
    Bus::fake();

    [, $node] = createServerModel();
    $node->forceFill(['status' => NodeStatus::UNREACHABLE, 'status_checked_at' => now()])->save();

    foreach (['servers:sync-rate-limits', 'servers:sync-usages', 'nodes:sync-port-forwards'] as $command) {
        $this->artisan($command)->assertSuccessful();
    }

    Bus::assertNothingBatched();
    Bus::assertNothingDispatched();
});

it('queues the others next to the jobs people wait for', function (): void {
    createServerModel();

    $this->artisan('servers:sync-usages')->assertSuccessful();
    $this->artisan('nodes:sync-port-forwards')->assertSuccessful();

    Queue::assertPushedOn(JobQueue::SYNC, SyncServerUsagesJob::class);
    Queue::assertPushedOn(JobQueue::SYNC, SyncPortForwardsJob::class);
});
