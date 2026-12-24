<?php

use App\Data\Server\Deployments\StepWaitData;
use App\Enums\Network\AddressState;
use App\Enums\Network\AddressStateReason;
use App\Enums\Node\ConnectionErrorCode;
use App\Enums\Server\DeploymentStatus;
use App\Enums\Server\DeploymentType;
use App\Enums\Server\MigrationDisposition;
use App\Enums\Server\ProgressMode;
use App\Enums\Server\ServerFlagReason;
use App\Enums\Server\ServerLifecycle;
use App\Jobs\Middleware\GiveUpOnFailure;
use App\Jobs\Server\DeleteVmJob;
use App\Jobs\Server\RemoveMigrationCopyJob;
use App\Jobs\Server\StopVmJob;
use App\Models\Address;
use App\Models\AddressBlock;
use App\Models\AddressBlockGroup;
use App\Models\Cluster;
use App\Models\Deployment;
use App\Models\Node;
use App\Models\Server;
use App\Models\ServerMigrationTransfer;
use App\Services\Nodes\NodeReachability;
use App\Services\Nodes\ServerPlacementService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Queue\QueueServiceProvider;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

const LEFTOVER_UUID = '3f0f4b52-6a3e-4a55-9f0c-6d9d3c0c7a01';

/** A VM as the fake nodes below keep it: `net0` and the like aren't needed to delete one. */
function leftoverVm(string $status = 'stopped', string $uuid = LEFTOVER_UUID): array
{
    return ['status' => $status, 'uuid' => $uuid];
}

/*
 * Two nodes that keep the VMs in `$this->vms`, by node and VMID, and the jobs and exports of their
 * Anchor. One in `$this->offline` doesn't answer.
 */
beforeEach(function () {
    app()->register(QueueServiceProvider::class, true);
    Queue::clearResolvedInstance('queue');
    config()->set('queue.default', 'sync');

    [$this->old, $this->new] = collect(['pve1', 'pve2'])->map(fn (string $name) => Node::factory()->create([
        'name' => $name,
        'display_name' => $name,
        'cluster_id' => Cluster::factory(),
        'agent_uuid' => (string) Str::uuid(),
        'agent_secret' => str_repeat('k', 32),
        'agent_public_url' => "https://anchor-{$name}.example.com",
        'agent_enrolled_at' => now(),
        'agent_last_seen_at' => now(),
        'agent_protocol_min' => 1,
        'agent_protocol_max' => 1,
        'agent_capabilities' => ['pve.proxy'],
    ]))->all();

    $this->server = Server::factory()->create([
        'node_id' => $this->old->id,
        'vmid' => 150,
        'smbios_uuid' => LEFTOVER_UUID,
        'lifecycle' => ServerLifecycle::MIGRATION_FAILED,
    ]);
    $this->vms = ['pve1' => [150 => leftoverVm()], 'pve2' => []];
    $this->jobs = [];
    $this->exports = [];
    $this->offline = [];
    $this->taskStatus = 'OK';
    $this->calls = [];

    $gone = fn (string $node, int $vmid) => Http::response(['message' => "Configuration file 'nodes/{$node}/qemu-server/{$vmid}.conf' does not exist"], 500);

    Http::fake(function (Request $request) use ($gone) {
        $url = parse_url($request->url(), PHP_URL_PATH);
        $node = str_contains($request->url(), 'pve1') ? 'pve1' : 'pve2';
        $method = $request->method();

        if (in_array($node, $this->offline, true)) {
            throw new ConnectionException("cURL error 7: Failed to connect to {$node}");
        }

        if (preg_match('~/templates/(jobs|installs)/([\w-]+)$~', $url, $job) === 1) {
            $id = $job[2];

            if (! isset($this->jobs[$id])) {
                return Http::response(['error' => 'no such template job'], 404);
            }

            if ($method === 'DELETE') {
                $this->calls[] = "{$node} cancel {$id}";
                $this->jobs[$id]['status'] = 'cancelled';
            }

            return Http::response(['id' => $id, 'progress' => 50, ...$this->jobs[$id]]);
        }

        if (preg_match('~/artifacts/([\w-]+)$~', $url, $artifact) === 1) {
            $isThere = in_array($artifact[1], $this->exports, true);
            $this->exports = array_values(array_diff($this->exports, [$artifact[1]]));

            return $isThere ? Http::response(['status' => 'ok']) : Http::response(['error' => 'no such artifact'], 404);
        }

        if (preg_match('~/qemu/(\d+)(/config|/status/current|/status/stop)?$~', $url, $guest) === 1) {
            $vmid = (int) $guest[1];
            $vm = $this->vms[$node][$vmid] ?? null;

            if ($vm === null) {
                return $gone($node, $vmid);
            }

            switch ($method.' '.($guest[2] ?? '')) {
                case 'GET /config':
                    return Http::response(['data' => ['smbios1' => "uuid={$vm['uuid']}"]]);
                case 'GET /status/current':
                    return Http::response(['data' => ['status' => $vm['status'], 'uptime' => 0, 'cpu' => 0, 'maxmem' => 1024, 'mem' => 0]]);
                case 'POST /status/stop':
                    $this->calls[] = "{$node} stop {$vmid}";
                    $this->vms[$node][$vmid]['status'] = 'stopped';

                    return Http::response(['data' => 'UPID:stop']);
                case 'DELETE ':
                    $this->calls[] = "{$node} delete {$vmid}";

                    if ($vm['status'] === 'stopped' && $this->taskStatus === 'OK') {
                        unset($this->vms[$node][$vmid]);
                    }

                    return Http::response(['data' => 'UPID:delete']);
            }
        }

        return Http::response(['data' => str_contains($url, '/tasks/')
            ? taskStatusFixture(['exitstatus' => $this->taskStatus])['data']
            : []]);
    });

    $this->migration = fn (array $state = []) => $this->server->deployments()->create([
        'type' => DeploymentType::MIGRATE,
        'status' => DeploymentStatus::FAILED,
        'should_start_on_completion' => false,
        'requested_at' => now(),
        ...$state,
    ]);
    $this->transfer = fn (array $state = [], array $deployment = []) => ServerMigrationTransfer::create([
        'deployment_id' => ($this->migration)($deployment)->id,
        'server_id' => $this->server->id,
        'source_node_id' => $this->old->id,
        'destination_node_id' => $this->new->id,
        'source_vmid' => 150,
        'destination_vmid' => 900,
        'destination_storage' => 'local-lvm',
        'disposition' => MigrationDisposition::Reallocate,
        'was_running' => true,
        'export_job_id' => 'job-export',
        'install_job_id' => 'job-install',
        ...$state,
    ]);
    // One that got the VM to its new node, and then couldn't switch the server over.
    $this->unswitched = function () {
        $this->vms = ['pve1' => [], 'pve2' => [900 => leftoverVm()]];

        $transfer = ($this->transfer)(['source_destroy_requested_at' => now(), 'source_destroyed_at' => now()]);
        $transfer->deployment->addSteps([['name' => 'rebind-network', 'status' => DeploymentStatus::FAILED, 'progress_mode' => ProgressMode::INDETERMINATE]]);

        return $transfer;
    };
    // The queue ends a job at its first exception here, instead of ten minutes later.
    $this->delete = fn () => rescue(
        fn () => $this->actingAs(admin())->deleteJson("/api/admin/servers/{$this->server->uuid}"),
        report: false,
    );
    $this->failure = fn () => $this->server->deployments()->where('type', DeploymentType::DELETE)->latest('id')->first()
        ->steps()->where('status', DeploymentStatus::FAILED)->sole();
});

it('deletes the VM on the new node of a server that could not be switched over to it', function () {
    ($this->unswitched)();

    ($this->delete)();

    expect($this->vms)->toBe(['pve1' => [], 'pve2' => []])
        ->and(Server::find($this->server->id))->toBeNull();
});

it('does the same in a cluster', function (string $step) {
    $this->new->update(['cluster_id' => $this->old->cluster_id]);
    $this->vms = ['pve1' => [], 'pve2' => [150 => leftoverVm()]];
    ($this->migration)(['context' => ['move' => ['node_id' => $this->new->id, 'disposition' => 'reallocate', 'addresses' => []]]])
        ->addSteps([['name' => $step, 'status' => DeploymentStatus::FAILED, 'progress_mode' => ProgressMode::INDETERMINATE]]);

    ($this->delete)();

    expect($this->vms['pve2'])->toBe([])
        ->and(Server::find($this->server->id))->toBeNull();
})->with([
    'the switch failed' => 'rebind-network',
    // Proxmox may have finished what nobody followed to its end.
    'nobody saw it get there' => 'migrate-vm',
]);

it('keeps the server, and says why, while the new node does not answer', function () {
    ($this->unswitched)();
    $this->offline = ['pve2'];

    ($this->delete)();

    expect($this->server->fresh()->lifecycle)->toBe(ServerLifecycle::DELETION_FAILED)
        ->and(($this->failure)())
        ->name->toBe('delete-vm')
        ->error_message->toContain('pve2');

    // Without its Anchor, the same through Proxmox itself.
    ServerMigrationTransfer::query()->update(['export_job_id' => null]);
    $this->jobs = [];
    $this->offline = [];
    ($this->delete)();

    expect($this->vms['pve2'])->toBe([])
        ->and(Server::find($this->server->id))->toBeNull();
});

it('keeps the server when Proxmox could not delete the VM there', function () {
    ($this->unswitched)();
    $this->taskStatus = "can't remove VM 900 - protection mode enabled";

    ($this->delete)();

    expect($this->server->fresh()->lifecycle)->toBe(ServerLifecycle::DELETION_FAILED)
        ->and(($this->failure)()->error_message)->toBe("Proxmox couldn't delete VMID 900 on pve2, which a migration left there: can't remove VM 900 - protection mode enabled");
});

it('leaves a VM alone that has its VMID there and is somebody else\'s', function () {
    ($this->unswitched)();
    $this->vms['pve2'][900] = leftoverVm('running', (string) Str::uuid());

    ($this->delete)();

    expect($this->vms['pve2'])->toHaveKey(900)
        ->and($this->calls)->toBe([])
        ->and(Server::find($this->server->id))->toBeNull();
});

it('gives back the addresses that were reserved on the new node', function (bool $noPurge) {
    $transfer = ($this->unswitched)();
    $pool = AddressBlockGroup::factory()->create();
    $address = Address::factory()->for(AddressBlock::factory()->for($pool, 'addressBlockGroup'))->create([
        'server_id' => null,
        'state' => AddressState::Reserved,
        'state_reason' => AddressStateReason::Migration,
        'migration_deployment_id' => $transfer->deployment_id,
    ]);

    $this->actingAs(admin())->deleteJson("/api/admin/servers/{$this->server->uuid}", ['no_purge' => $noPurge])->assertNoContent();

    expect($address->fresh())->state->toBe(AddressState::Available)->state_reason->toBeNull()
        ->and(Server::find($this->server->id))->toBeNull()
        // Only taken out of Convoy, its VM stays wherever it is.
        ->and($this->vms['pve2'])->toHaveCount($noPurge ? 1 : 0);
})->with(['with its VM' => false, 'only from Convoy' => true]);

it('deletes the copy of a migration that was undone, which could not be removed then', function () {
    $this->vms['pve2'][900] = leftoverVm();
    ($this->transfer)(['rolled_back_at' => now()]);

    ($this->delete)();

    expect($this->vms)->toBe(['pve1' => [], 'pve2' => []])
        ->and(Server::find($this->server->id))->toBeNull();
});

it('deletes the old VM that nobody saw go, also when it runs', function () {
    $this->vms = ['pve1' => [150 => leftoverVm('running')], 'pve2' => [900 => leftoverVm()]];
    $this->server->update(['node_id' => $this->new->id, 'vmid' => 900, 'lifecycle' => ServerLifecycle::READY]);
    ($this->transfer)(['source_destroy_requested_at' => now()], ['status' => DeploymentStatus::COMPLETED]);

    ($this->delete)();

    expect($this->vms)->toBe(['pve1' => [], 'pve2' => []])
        ->and($this->calls)->toContain('pve1 stop 150', 'pve1 delete 150')
        ->and(Server::find($this->server->id))->toBeNull();
});

/** Runs both jobs of a deletion like the queue, which comes back to one that was released. */
function deletionJobs(object $test): array
{
    $steps = $test->server->deployments()->create([
        'type' => DeploymentType::DELETE,
        'status' => DeploymentStatus::RUNNING,
        'should_start_on_completion' => false,
        'requested_at' => now(),
    ])->addSteps(array_map(fn (string $name) => [
        'name' => $name, 'status' => DeploymentStatus::PENDING, 'progress_mode' => ProgressMode::INDETERMINATE,
    ], ['stop-vm', 'delete-vm']));

    return [
        fn () => app()->call([(new StopVmJob($steps[0]->fresh()))->withFakeQueueInteractions(), 'handle']),
        fn () => app()->call([(new DeleteVmJob($steps[1]->fresh()))->withFakeQueueInteractions(), 'handle']),
        ...$steps,
    ];
}

it('ends an export that still runs before it stops the VM, and deletes its archive', function () {
    ($this->transfer)(['rolled_back_at' => now(), 'install_job_id' => null]);
    $this->vms['pve1'][150] = leftoverVm('running');
    $this->jobs = ['job-export' => ['status' => 'dumping']];
    [$stop, , $step] = deletionJobs($this);

    // The export's lock would refuse the stop.
    $stop();
    expect($this->calls)->toBe(['pve1 cancel job-export'])
        ->and($step->fresh()->status)->toBe(DeploymentStatus::RUNNING);

    // It was done before it could be canceled.
    $this->jobs = ['job-export' => ['status' => 'completed', 'artifact' => 'artifact-1']];
    $this->exports = ['artifact-1'];
    $stop();
    expect($this->exports)->toBe([])
        ->and($this->calls)->toBe(['pve1 cancel job-export', 'pve1 stop 150']);
});

it('deletes an archive that an undone migration could not', function () {
    $this->exports = ['artifact-1'];
    ($this->transfer)(['rolled_back_at' => now(), 'install_job_id' => null, 'artifact' => 'artifact-1']);

    ($this->delete)();

    expect($this->exports)->toBe([])
        ->and(Server::find($this->server->id))->toBeNull();
});

it('does not ask for exports that Anchor has deleted by itself', function () {
    ($this->transfer)(['rolled_back_at' => now(), 'install_job_id' => null, 'artifact' => 'artifact-1']);
    $this->travel(2)->days();

    ($this->delete)();

    Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/artifacts/') || str_contains($request->url(), '/templates/'));
    expect(Server::find($this->server->id))->toBeNull();
});

it('names the other node while the deletion waits for it', function () {
    ($this->unswitched)();
    $this->offline = ['pve2'];
    [, , , $step] = deletionJobs($this);
    $job = (new DeleteVmJob($step->fresh()))->withFakeQueueInteractions();

    rescue(fn () => (new GiveUpOnFailure(minutes: 10))->handle($job, fn () => app()->call([$job, 'handle'])), report: false);
    app(NodeReachability::class)->markDown($this->new, ConnectionErrorCode::TIMEOUT, 'down');

    // Tried again for ten minutes.
    $job->assertNotFailed();
    $this->actingAs(admin());
    expect(StepWaitData::fromStep($step->fresh(), namesNode: true)->node)->toBe('pve2');
});

it('ends a copy that is still being made', function () {
    ($this->transfer)(['rolled_back_at' => now(), 'export_job_id' => null]);
    $this->jobs = ['job-install' => ['status' => 'restoring']];
    [, $delete, , $step] = deletionJobs($this);

    $delete();
    expect($this->calls)->toBe(['pve1 delete 150', 'pve2 cancel job-install'])
        ->and($step->fresh()->status)->toBe(DeploymentStatus::RUNNING);

    // Anchor may need a moment to remove what it had restored.
    $this->vms['pve2'][900] = ['status' => 'stopped', 'uuid' => ''];
    $delete();
    expect($step->fresh()->status)->toBe(DeploymentStatus::RUNNING);

    $this->vms['pve2'] = [];
    $delete();
    expect($step->fresh()->status)->toBe(DeploymentStatus::COMPLETED);
});

it('needs no other node for a server whose migrations left nothing', function () {
    $this->server->update(['node_id' => $this->new->id, 'vmid' => 900, 'lifecycle' => ServerLifecycle::READY]);
    $this->vms = ['pve1' => [], 'pve2' => [900 => leftoverVm()]];
    $this->offline = ['pve1'];
    // One that was undone and cleaned up after, and one that worked.
    ($this->transfer)(['rolled_back_at' => now(), 'export_job_id' => null, 'install_job_id' => null]);
    ($this->transfer)(['source_destroy_requested_at' => now(), 'source_destroyed_at' => now(), 'sha256' => str_repeat('a', 64)], ['status' => DeploymentStatus::COMPLETED]);

    ($this->delete)();

    expect($this->vms['pve2'])->toBe([])
        ->and(Server::find($this->server->id))->toBeNull();
});

it('remembers that the copy of an undone migration is gone', function (bool $isThere) {
    $transfer = ($this->transfer)(['rolled_back_at' => now()]);
    $this->vms['pve2'] = $isThere ? [900 => leftoverVm()] : [];

    app()->call([new RemoveMigrationCopyJob($transfer->id), 'handle']);

    expect($this->vms['pve2'])->toBe([])
        ->and($transfer->fresh()->install_job_id)->toBeNull();
})->with(['removed' => true, 'never made' => false]);

it('comes back for a copy whose restore could not be canceled at once', function () {
    $transfer = ($this->transfer)(['rolled_back_at' => now()]);
    $this->jobs = ['job-install' => ['status' => 'downloading']];

    $job = (new RemoveMigrationCopyJob($transfer->id))->withFakeQueueInteractions();
    app()->call([$job, 'handle']);

    $job->assertReleased(15);
    expect($this->calls)->toBe(['pve2 cancel job-install'])
        ->and($transfer->fresh()->install_job_id)->toBe('job-install');
});

it('remembers that the old VM is gone when its node says so', function () {
    $transfer = ($this->transfer)(['source_destroy_requested_at' => now()], ['status' => DeploymentStatus::COMPLETED]);
    $transfer->flagSourceForReview();

    app(ServerPlacementService::class)->settleMigrationSources($this->old, new Collection);

    expect($transfer->fresh()->source_destroyed_at)->not->toBeNull()
        ->and($this->server->fresh()->flag_reason)->not->toBe(ServerFlagReason::MIGRATION_SOURCE_UNCONFIRMED);
});

it('keeps a failed migration for as long as the server needs it', function () {
    $migration = ($this->unswitched)()->deployment;
    $this->travel(1)->years();

    $this->artisan('maintenance:prune-deployments')->assertSuccessful();
    expect(Deployment::find($migration->id))->not->toBeNull();

    $this->server->update(['lifecycle' => ServerLifecycle::READY]);
    $this->artisan('maintenance:prune-deployments')->assertSuccessful();
    expect(Deployment::find($migration->id))->toBeNull();
});
