<?php

use App\Data\Server\Deployments\StepWaitData;
use App\Enums\Network\AddressState;
use App\Enums\Network\AddressStateReason;
use App\Enums\Node\ConnectionErrorCode;
use App\Enums\Server\DeploymentStatus;
use App\Enums\Server\DeploymentType;
use App\Enums\Server\ImportBlockReason;
use App\Enums\Server\MigrationDisposition;
use App\Enums\Server\ProgressMode;
use App\Enums\Server\ServerFlagReason;
use App\Enums\Server\ServerLifecycle;
use App\Exceptions\Service\Server\GuestImportRefusedException;
use App\Exceptions\Service\Server\LeftoverInUseException;
use App\Jobs\Middleware\GiveUpOnFailure;
use App\Jobs\Server\DeleteVmJob;
use App\Jobs\Server\RemoveLeftoverGuestJob;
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
use App\Models\Storage;
use App\Models\User;
use App\Services\Nodes\NodeReachability;
use App\Services\Nodes\NodeStatusPollService;
use App\Services\Nodes\ServerPlacementService;
use App\Services\Servers\GuestImportService;
use App\Services\Servers\LeftoverGuestService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Queue\QueueServiceProvider;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;

const LEFTOVER_UUID = '3f0f4b52-6a3e-4a55-9f0c-6d9d3c0c7a01';

/** A VM as the fake nodes below keep it: `net0` and the like aren't needed to delete one. */
function leftoverVm(string $status = 'stopped', string $uuid = LEFTOVER_UUID): array
{
    return ['status' => $status, 'uuid' => $uuid];
}

/*
 * Two nodes that keep the VMs in `$this->vms`, by node and VMID, and the jobs and exports of their
 * Anchor. One in `$this->offline` doesn't answer. Tasks run while `$this->taskStatus` is null.
 */
beforeEach(function (): void {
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

        if (str_ends_with($url, '/cluster/resources')) {
            return Http::response(['data' => collect($this->vms[$node])->map(fn (array $vm, int $vmid) => [
                'type' => 'qemu', 'id' => "qemu/{$vmid}", 'name' => "vm-{$vmid}", 'status' => $vm['status'], 'vmid' => $vmid, 'node' => $node,
            ])->values()->all()]);
        }

        if (preg_match('~/qemu/(\d+)(/config|/status/current|/status/stop)?$~', $url, $guest) === 1) {
            $vmid = (int) $guest[1];
            $vm = $this->vms[$node][$vmid] ?? null;

            if ($vm === null) {
                return $gone($node, $vmid);
            }

            switch ($method.' '.($guest[2] ?? '')) {
                case 'GET /config':
                    return Http::response(['data' => ['name' => 'copy', 'cores' => 1, 'memory' => 1024, 'digest' => 'abc', ...$vm['config'] ?? [], 'smbios1' => "uuid={$vm['uuid']}"]]);
                case 'PUT /config':
                    if ($request['smbios1'] ?? null) {
                        $this->vms[$node][$vmid]['uuid'] = Str::after($request['smbios1'], 'uuid=');
                    }

                    return Http::response(['data' => null]);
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
            ? taskStatusFixture($this->taskStatus === null ? ['status' => 'running', 'exitstatus' => null] : ['exitstatus' => $this->taskStatus])['data']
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

it('deletes the VM on the new node of a server that could not be switched over to it', function (): void {
    ($this->unswitched)();

    ($this->delete)();

    expect($this->vms)->toBe(['pve1' => [], 'pve2' => []])
        ->and(Server::find($this->server->id))->toBeNull();
});

it('does the same in a cluster', function (string $step): void {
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

it('keeps the server, and says why, while the new node does not answer', function (): void {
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

it('keeps the server when Proxmox could not delete the VM there', function (): void {
    ($this->unswitched)();
    $this->taskStatus = "can't remove VM 900 - protection mode enabled";

    ($this->delete)();

    expect($this->server->fresh()->lifecycle)->toBe(ServerLifecycle::DELETION_FAILED)
        ->and(($this->failure)()->error_message)->toBe("Proxmox couldn't delete VMID 900 on pve2, which a migration left there: can't remove VM 900 - protection mode enabled");
});

it('leaves a VM alone that has its VMID there and is somebody else\'s', function (): void {
    ($this->unswitched)();
    $this->vms['pve2'][900] = leftoverVm('running', (string) Str::uuid());

    ($this->delete)();

    expect($this->vms['pve2'])->toHaveKey(900)
        ->and($this->calls)->toBe([])
        ->and(Server::find($this->server->id))->toBeNull();
});

/** Takes a VM into Convoy as a server of its own, like the import page. */
function importLeftover(object $test, Node $node, int $vmid): Server
{
    $storage = Storage::factory()->create(['name' => 'local-lvm', 'cluster_id' => $node->cluster_id]);
    $node->storages()->attach($storage);
    $test->vms[$node->name][$vmid]['config'] = [
        'boot' => 'order=scsi0', 'scsi0' => "local-lvm:vm-{$vmid}-disk-0,size=8G", 'ipconfig0' => 'ip=192.0.2.10/24',
    ];

    $test->actingAs(admin())->postJson("/api/admin/servers/import/guests/{$node->id}/{$vmid}", [
        'user_id' => User::factory()->create()->id,
        'name' => 'copy',
        'hostname' => 'copy.example.com',
        'limits' => ['bandwidth' => -1, 'speed_limit' => null, 'backups' => ['count' => 0, 'size' => 0]],
        'digest' => 'abc',
        'addresses' => [['ip' => '192.0.2.10', 'decision' => 'remove']],
        'remove_interfaces' => [],
    ])->assertSuccessful();

    return Server::query()->where('node_id', $node->id)->where('vmid', $vmid)->sole();
}

it('keeps the copy of an undone migration that was imported as a server of its own', function (bool $hasOwnUuid): void {
    $this->vms['pve2'][900] = leftoverVm();
    $transfer = ($this->transfer)(['rolled_back_at' => now()]);

    // The old node doesn't say that it still has the server's VM, so the copy stays.
    $this->offline = ['pve1'];
    rescue(fn () => app()->call([new RemoveMigrationCopyJob($transfer->id), 'handle']), report: false);
    expect($this->vms['pve2'])->toHaveKey(900);

    $imported = importLeftover($this, $this->new, 900);
    $this->vms['pve2'][900]['status'] = 'running';
    $this->offline = [];

    expect($imported->smbios_uuid)->toBe($this->vms['pve2'][900]['uuid'])->not->toBe(LEFTOVER_UUID)
        // Of backups made before it was started with the new one.
        ->and($imported->hasHadGuest(LEFTOVER_UUID))->toBeTrue();

    if (! $hasOwnUuid) {
        // As imported by an older version of the panel.
        $this->vms['pve2'][900]['uuid'] = LEFTOVER_UUID;
        $imported->update(['smbios_uuid' => null]);
    }

    app()->call([new RemoveMigrationCopyJob($transfer->id), 'handle']);
    ($this->delete)();

    expect($this->calls)->toBe(['pve1 stop 150', 'pve1 delete 150'])
        ->and($this->vms['pve2'])->toHaveKey(900)
        ->and(Server::find($this->server->id))->toBeNull()
        ->and(Server::find($imported->id))->not->toBeNull();
})->with(['with a UUID of its own' => true, 'with the UUID of the first server' => false]);

it('does not offer the VM of a server that is on its way there for import', function (Closure $setUp): void {
    $setUp->call($this);
    $imports = app(GuestImportService::class);

    expect($imports->importable()->guests)->toBe([])
        ->and($imports->preview($this->new, 900)->blockReason)->toBe(ImportBlockReason::VmidTaken);

    // Undone, it is nobody's.
    ServerMigrationTransfer::query()->update(['rolled_back_at' => now()]);
    expect($imports->importable()->guests)->toHaveCount(1);
})->with([
    'with a migration that still runs' => [function (): void {
        $this->vms['pve2'][900] = leftoverVm();
        ($this->transfer)([], ['status' => DeploymentStatus::RUNNING]);
    }],
    'with one that could not switch it over' => [fn () => ($this->unswitched)()],
]);

it('keeps the old VM of a finished migration that was imported', function (): void {
    $this->vms = ['pve1' => [150 => leftoverVm('running')], 'pve2' => [900 => leftoverVm()]];
    $this->server->update(['node_id' => $this->new->id, 'vmid' => 900, 'lifecycle' => ServerLifecycle::READY]);
    ($this->transfer)(['source_destroy_requested_at' => now()], ['status' => DeploymentStatus::COMPLETED]);
    Server::factory()->create(['node_id' => $this->old->id, 'vmid' => 150, 'smbios_uuid' => null]);

    ($this->delete)();

    expect($this->calls)->toBe(['pve2 stop 900', 'pve2 delete 900'])
        ->and($this->vms['pve1'])->toHaveKey(150)
        ->and(Server::find($this->server->id))->toBeNull();
});

it('deletes the server\'s own VM when an old record on another node of the cluster has its VMID', function (): void {
    // The other node had a VM 150 as well, until it was reinstalled and joined this cluster.
    $this->new->update(['cluster_id' => $this->old->cluster_id]);
    $old = Server::factory()->create(['node_id' => $this->new->id, 'vmid' => 150, 'smbios_uuid' => (string) Str::uuid()]);
    $this->vms['pve1'][150] = leftoverVm('running');
    $this->server->update(['lifecycle' => ServerLifecycle::READY]);

    ($this->delete)();

    expect($this->calls)->toBe(['pve1 stop 150', 'pve1 delete 150'])
        ->and(Server::find($this->server->id))->toBeNull()
        ->and(Server::find($old->id))->not->toBeNull();
});

it('does not end the deletion, or free the addresses, when nothing says which of two servers the VM is', function (): void {
    Server::factory()->create(['node_id' => $this->old->id, 'vmid' => 150, 'smbios_uuid' => LEFTOVER_UUID]);
    $address = Address::factory()->create(['server_id' => $this->server->id, 'state' => AddressState::Assigned]);
    $this->vms['pve1'][150] = leftoverVm('running');
    $this->server->update(['lifecycle' => ServerLifecycle::READY]);

    ($this->delete)();

    expect($this->calls)->toBe([])
        ->and($this->server->fresh()->lifecycle)->toBe(ServerLifecycle::DELETION_FAILED)
        ->and(($this->failure)()->error_message)->toContain('VMID 150')
        ->and($address->fresh())->server_id->toBe($this->server->id)->state->toBe(AddressState::Assigned);
});

it('lets an import and a deletion of the same VM wait for each other', function (): void {
    $this->vms['pve2'][900] = leftoverVm();
    $guests = app(LeftoverGuestService::class);
    $remove = fn () => $guests->remove($this->server, $this->new, 900);

    expect($guests->keepDuring($this->new, 900, $remove))->toBeFalse()
        ->and($this->calls)->toBe([]);

    // Large disks take longer than one look at the task.
    Sleep::fake();
    $this->taskStatus = null;
    expect($remove())->toBeFalse()
        ->and($remove())->toBeFalse()
        ->and($this->calls)->toBe(['pve2 delete 900'])
        ->and(fn () => $guests->keepDuring($this->new, 900, fn () => true))->toThrow(GuestImportRefusedException::class);

    // Proxmox gave up.
    $this->taskStatus = 'can\'t lock file';
    expect($remove)->toThrow(RuntimeException::class)
        ->and($guests->keepDuring($this->new, 900, fn () => true))->toBeTrue();

    $this->taskStatus = 'OK';
    expect($remove())->toBeTrue()
        ->and($this->vms['pve2'])->toBe([]);
});

it('gives back the addresses that were reserved on the new node', function (bool $noPurge): void {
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

it('deletes the copy of a migration that was undone, which could not be removed then', function (): void {
    $this->vms['pve2'][900] = leftoverVm();
    ($this->transfer)(['rolled_back_at' => now()]);

    ($this->delete)();

    expect($this->vms)->toBe(['pve1' => [], 'pve2' => []])
        ->and(Server::find($this->server->id))->toBeNull();
});

it('deletes the old VM that nobody saw go', function (): void {
    $this->vms = ['pve1' => [150 => leftoverVm()], 'pve2' => [900 => leftoverVm()]];
    $this->server->update(['node_id' => $this->new->id, 'vmid' => 900, 'lifecycle' => ServerLifecycle::READY]);
    ($this->transfer)(['source_destroy_requested_at' => now()], ['status' => DeploymentStatus::COMPLETED]);

    ($this->delete)();

    expect($this->vms)->toBe(['pve1' => [], 'pve2' => []])
        ->and(Server::find($this->server->id))->toBeNull();
});

it('leaves a VM alone that somebody started, and says so', function (Closure $setUp, string $node, int $vmid): void {
    $setUp->call($this);
    $this->vms[$node][$vmid]['status'] = 'running';

    ($this->delete)();

    expect($this->vms[$node])->toHaveKey($vmid)
        ->and(implode(' ', $this->calls))->not->toContain($node)
        ->and($this->server->fresh()->lifecycle)->toBe(ServerLifecycle::DELETION_FAILED)
        ->and(($this->failure)())->name->toBe('delete-vm')->error_message->toContain("VMID {$vmid} on {$node} is running");

    // Off, nobody needs it.
    $this->vms[$node][$vmid]['status'] = 'stopped';
    ($this->delete)();

    expect($this->vms[$node])->toBe([])
        ->and(Server::find($this->server->id))->toBeNull();
})->with([
    // The old node broke during the migration and was reinstalled, so this has the current data.
    'the copy of an undone migration' => [function (): void {
        $this->vms = ['pve1' => [], 'pve2' => [900 => leftoverVm()]];
        ($this->transfer)(['rolled_back_at' => now()]);
    }, 'pve2', 900],
    'the only VM of a server that could not be switched over' => [fn () => ($this->unswitched)(), 'pve2', 900],
    'the old VM of a finished migration' => [function (): void {
        $this->vms = ['pve1' => [150 => leftoverVm()], 'pve2' => [900 => leftoverVm()]];
        $this->server->update(['node_id' => $this->new->id, 'vmid' => 900, 'lifecycle' => ServerLifecycle::READY]);
        ($this->transfer)(['source_destroy_requested_at' => now()], ['status' => DeploymentStatus::COMPLETED]);
    }, 'pve1', 150],
]);

it('does not come back for a copy that was started', function (): void {
    $this->vms['pve2'][900] = leftoverVm('running');
    $transfer = ($this->transfer)(['rolled_back_at' => now()]);
    $removals = [
        new RemoveMigrationCopyJob($transfer->id),
        new RemoveLeftoverGuestJob($this->server->id + 1, LEFTOVER_UUID, $this->new->id, 900),
    ];

    foreach ($removals as $removal) {
        app()->call([$removal->withFakeQueueInteractions(), 'handle']);
        $removal->assertFailedWith(LeftoverInUseException::class);
    }

    expect($this->calls)->toBe([])
        ->and($this->vms['pve2'])->toHaveKey(900);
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

it('ends an export that still runs before it stops the VM, and deletes its archive', function (): void {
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

it('deletes an archive that an undone migration could not', function (): void {
    $this->exports = ['artifact-1'];
    ($this->transfer)(['rolled_back_at' => now(), 'install_job_id' => null, 'artifact' => 'artifact-1']);

    ($this->delete)();

    expect($this->exports)->toBe([])
        ->and(Server::find($this->server->id))->toBeNull();
});

it('does not ask for exports that Anchor has deleted by itself', function (): void {
    ($this->transfer)(['rolled_back_at' => now(), 'install_job_id' => null, 'artifact' => 'artifact-1']);
    $this->travel(2)->days();

    ($this->delete)();

    Http::assertNotSent(fn (Request $request) => str_contains($request->url(), '/artifacts/') || str_contains($request->url(), '/templates/'));
    expect(Server::find($this->server->id))->toBeNull();
});

it('names the other node while the deletion waits for it', function (): void {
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

it('ends a copy that is still being made', function (): void {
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

it('needs no other node for a server whose migrations left nothing', function (): void {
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

it('deletes the server without a node that may only have something left', function (Closure $setUp, string $offline, ?array $job): void {
    Queue::fake([RemoveLeftoverGuestJob::class]);
    $setUp->call($this);
    $this->offline = [$offline];

    ($this->delete)();

    expect(collect($this->vms)->except($offline)->flatten(1)->all())->toBe([])
        ->and(Server::find($this->server->id))->toBeNull();
    $job === null
        ? Queue::assertNotPushed(RemoveLeftoverGuestJob::class)
        : Queue::assertPushed(fn (RemoveLeftoverGuestJob $removal) => [$removal->nodeId, $removal->vmid, $removal->installJobId] === [$this->{$job[0]}->id, ...array_slice($job, 1)]
            && $removal->smbiosUuid === LEFTOVER_UUID);
})->with([
    'the copy of an undone migration' => [function (): void {
        ($this->transfer)(['rolled_back_at' => now()]);
    }, 'pve2', ['new', 900, 'job-install']],
    'the old VM that nobody saw go' => [function (): void {
        $this->vms = ['pve1' => [150 => leftoverVm()], 'pve2' => [900 => leftoverVm()]];
        $this->server->update(['node_id' => $this->new->id, 'vmid' => 900, 'lifecycle' => ServerLifecycle::READY]);
        ($this->transfer)(['source_destroy_requested_at' => now()], ['status' => DeploymentStatus::COMPLETED]);
    }, 'pve1', ['old', 150, null]],
    'the archive of a finished one' => [function (): void {
        $this->vms = ['pve1' => [], 'pve2' => [900 => leftoverVm()]];
        $this->server->update(['node_id' => $this->new->id, 'vmid' => 900, 'lifecycle' => ServerLifecycle::READY]);
        ($this->transfer)(['source_destroy_requested_at' => now(), 'source_destroyed_at' => now(), 'artifact' => 'artifact-1'], ['status' => DeploymentStatus::COMPLETED]);
    }, 'pve1', null],
    'one in the cluster, with the VM gone since an earlier deletion' => [function (): void {
        $this->new->update(['cluster_id' => $this->old->cluster_id]);
        $this->vms = ['pve1' => [], 'pve2' => []];
        ($this->migration)(['context' => ['move' => ['node_id' => $this->new->id, 'disposition' => 'reallocate', 'addresses' => []]]])
            ->addSteps([['name' => 'migrate-vm', 'status' => DeploymentStatus::FAILED, 'progress_mode' => ProgressMode::INDETERMINATE]]);
    }, 'pve2', ['new', 150, null]],
    // Moved there and switched over, then moved on.
    'one that a later migration left' => [function (): void {
        ($this->transfer)(['source_vmid' => 140, 'source_destroy_requested_at' => now(), 'source_destroyed_at' => now()]);
        $this->travel(1)->minutes();
        ($this->transfer)(['source_node_id' => $this->new->id, 'source_vmid' => 900, 'destination_node_id' => $this->old->id, 'destination_vmid' => 150, 'source_destroy_requested_at' => now(), 'source_destroyed_at' => now(), 'sha256' => str_repeat('a', 64)], ['status' => DeploymentStatus::COMPLETED]);
    }, 'pve2', ['new', 900, 'job-install']],
]);

it('deletes the server when a half-made copy does not say whose it is', function (): void {
    Queue::fake([RemoveLeftoverGuestJob::class]);
    $this->vms['pve2'][900] = ['status' => 'stopped', 'uuid' => ''];
    ($this->transfer)(['rolled_back_at' => now(), 'export_job_id' => null]);
    [, $delete, , $step] = deletionJobs($this);

    $delete();
    expect($step->fresh()->status)->toBe(DeploymentStatus::RUNNING);

    $this->travel(3)->minutes();
    $delete();
    expect($step->fresh()->status)->toBe(DeploymentStatus::COMPLETED)
        ->and($this->vms['pve2'])->toHaveKey(900);
    Queue::assertPushed(RemoveLeftoverGuestJob::class);
});

it('deletes what is left of a deleted server when its node is back', function (): void {
    $this->vms['pve2'][900] = leftoverVm();
    $this->jobs = ['job-install' => ['status' => 'restoring']];
    $this->offline = ['pve2'];
    $id = $this->server->id;
    $this->server->delete();
    $run = function () use ($id) {
        $job = (new RemoveLeftoverGuestJob($id, LEFTOVER_UUID, $this->new->id, 900, 'job-install'))->withFakeQueueInteractions();
        app()->call([$job, 'handle']);

        return $job;
    };

    $run()->assertReleased(600);

    // What it restores is still coming.
    $this->offline = [];
    $run()->assertReleased(15);
    expect($this->calls)->toBe(['pve2 cancel job-install']);

    $run()->assertNotReleased();
    expect($this->vms['pve2'])->toBe([]);
});

it('leaves what it could not delete within a day to an administrator, among the VMs that aren\'t in Convoy', function (): void {
    $this->freezeTime();
    $this->vms['pve2'][900] = leftoverVm();
    ($this->transfer)(['rolled_back_at' => now()]);
    $this->offline = ['pve2'];
    Queue::fake([RemoveLeftoverGuestJob::class]);

    ($this->delete)();

    $removal = Queue::pushed(RemoveLeftoverGuestJob::class)->sole();
    expect($removal->retryUntil()->equalTo(now()->addDay()))->toBeTrue();

    $this->offline = [];
    app(NodeStatusPollService::class)->handle($this->new);

    $this->getJson("/api/admin/nodes/{$this->new->id}/guests")->assertJsonPath('data.unmanaged_count', 1);
});

it('leaves a VM alone that is not the deleted server\'s, or not left over anymore', function (Closure $setUp): void {
    $this->vms['pve2'][900] = leftoverVm();
    $id = $this->server->id;
    $setUp->call($this);

    app()->call([new RemoveLeftoverGuestJob($id, LEFTOVER_UUID, $this->new->id, 900), 'handle']);

    expect($this->vms['pve2'])->toHaveKey(900)
        ->and($this->calls)->toBe([]);
})->with([
    'imported' => [function (): void {
        $this->server->delete();
        importLeftover($this, $this->new, 900);
    }],
    'imported, and on its way back there' => [function (): void {
        $this->server->delete();
        $this->server = Server::factory()->create(['node_id' => $this->old->id, 'vmid' => 151, 'smbios_uuid' => LEFTOVER_UUID]);
        ($this->transfer)([], ['status' => DeploymentStatus::RUNNING]);
    }],
    'somebody else\'s' => [function (): void {
        $this->server->delete();
        $this->vms['pve2'][900] = leftoverVm(uuid: (string) Str::uuid());
    }],
    'of a server that came back with a backup of the panel' => [fn () => null],
]);

it('remembers that the copy of an undone migration is gone', function (bool $isThere): void {
    $transfer = ($this->transfer)(['rolled_back_at' => now()]);
    $this->vms['pve2'] = $isThere ? [900 => leftoverVm()] : [];

    app()->call([new RemoveMigrationCopyJob($transfer->id), 'handle']);

    expect($this->vms['pve2'])->toBe([])
        ->and($transfer->fresh()->install_job_id)->toBeNull();
})->with(['removed' => true, 'never made' => false]);

it('comes back for a copy whose restore could not be canceled at once', function (): void {
    $transfer = ($this->transfer)(['rolled_back_at' => now()]);
    $this->jobs = ['job-install' => ['status' => 'downloading']];

    $job = (new RemoveMigrationCopyJob($transfer->id))->withFakeQueueInteractions();
    app()->call([$job, 'handle']);

    $job->assertReleased(15);
    expect($this->calls)->toBe(['pve2 cancel job-install'])
        ->and($transfer->fresh()->install_job_id)->toBe('job-install');
});

it('remembers that the old VM is gone when its node says so', function (): void {
    $transfer = ($this->transfer)(['source_destroy_requested_at' => now()], ['status' => DeploymentStatus::COMPLETED]);
    $transfer->flagSourceForReview();

    app(ServerPlacementService::class)->settleMigrationSources($this->old, new Collection);

    expect($transfer->fresh()->source_destroyed_at)->not->toBeNull()
        ->and($this->server->fresh()->flag_reason)->not->toBe(ServerFlagReason::MIGRATION_SOURCE_UNCONFIRMED);
});

it('keeps a failed migration for as long as the server needs it', function (): void {
    $migration = ($this->unswitched)()->deployment;
    $this->travel(1)->years();

    $this->artisan('maintenance:prune-deployments')->assertSuccessful();
    expect(Deployment::find($migration->id))->not->toBeNull();

    $this->server->update(['lifecycle' => ServerLifecycle::READY]);
    $this->artisan('maintenance:prune-deployments')->assertSuccessful();
    expect(Deployment::find($migration->id))->toBeNull();
});
