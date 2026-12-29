<?php

use App\Enums\Server\DeploymentStatus;
use App\Enums\Server\DeploymentType;
use App\Enums\Server\PowerCommand;
use App\Enums\Server\PowerState;
use App\Enums\Server\ProgressMode;
use App\Enums\Server\ServerLifecycle;
use App\Jobs\Server\CompleteDeploymentJob;
use App\Jobs\Server\SendPowerCommandJob;
use App\Models\Deployment;
use App\Services\Nodes\GuestStateCache;
use App\Services\Proxmox\Server\ProxmoxPowerClient;
use Illuminate\Queue\QueueServiceProvider;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Queue;

it('flips the server to ready once the chain finishes', function (): void {
    fakeProxmox();
    app()->register(QueueServiceProvider::class, true);
    Queue::clearResolvedInstance('queue');
    config()->set('queue.default', 'sync');

    [, , $server] = createServerModel();

    $deployment = Deployment::create([
        'server_id' => $server->id,
        'template_id' => null,
        'type' => DeploymentType::IMPORT,
        'status' => DeploymentStatus::PENDING,
        'should_start_on_completion' => true,
        'requested_at' => now(),
    ]);

    $power = Mockery::mock(ProxmoxPowerClient::class);
    $power->shouldReceive('setServer')->andReturnSelf();
    $power->shouldReceive('send')->andReturn('UPID:start');
    app()->instance(ProxmoxPowerClient::class, $power);

    $step = $deployment->addSteps([[
        'name' => 'start-vm',
        'status' => DeploymentStatus::PENDING,
        'progress_mode' => ProgressMode::INDETERMINATE,
    ]])[0];

    $server->update(['lifecycle' => ServerLifecycle::INSTALLING]);

    Bus::chain([
        new SendPowerCommandJob($step, PowerCommand::START),
        new CompleteDeploymentJob($deployment),
    ])->dispatch();

    expect($server->fresh()->lifecycle)->toBe(ServerLifecycle::READY)
        ->and($deployment->fresh()->status)->toBe(DeploymentStatus::COMPLETED)
        ->and($step->fresh()->status)->toBe(DeploymentStatus::COMPLETED)
        // The list says so at once, not at the node's next poll.
        ->and(app(GuestStateCache::class)->stateFor($server))->toBe(PowerState::RUNNING);
});
