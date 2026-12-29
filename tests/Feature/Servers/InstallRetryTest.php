<?php

use App\Data\Server\Deployments\InstallSettingsData;
use App\Enums\Server\DeploymentStatus;
use App\Enums\Server\DeploymentType;
use App\Enums\Server\PowerState;
use App\Enums\Server\ServerLifecycle;
use App\Enums\Server\ServerPermission;
use App\Jobs\Server\CompleteDeploymentJob;
use App\Jobs\Server\DeleteVmJob;
use App\Jobs\Server\ImportVmJob;
use App\Jobs\Server\StopVmJob;
use App\Jobs\Server\SyncServerProxmoxTagsJob;
use App\Jobs\Server\SyncServerRateLimitJob;
use App\Models\Deployment;
use App\Models\ImageGroup;
use App\Models\Server;
use App\Models\User;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use App\Services\Nodes\GuestStateCache;
use App\Services\Servers\ServerOwnershipService;
use App\Support\Webhooks\WebhookEvents;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/** @param array<string, mixed> $attributes */
function installOf(Server $server, array $attributes = []): Deployment
{
    return $server->deployments()->create([
        'type' => DeploymentType::INSTALL,
        'status' => DeploymentStatus::RUNNING,
        'should_start_on_completion' => true,
        'requested_at' => now(),
        'started_at' => now(),
        ...$attributes,
    ]);
}

beforeEach(function (): void {
    [$this->owner, $this->node, $this->server] = createServerModel();
    $this->server->update(['smbios_uuid' => null, 'lifecycle' => ServerLifecycle::DEFERRED_OS_SELECTION]);
    $this->url = "/api/client/v1/servers/{$this->server->uuid}";
});

it('hands the settings of a failed install back, but not the password', function (): void {
    fakeProxmox();
    $this->actingAs($this->owner)->withSession(confirmedSession())
        ->postJson("{$this->url}/settings/reinstall", [
            'image_uuid' => installableImage()->uuid,
            'account_password' => 'Correct-Horse-9!',
            'ssh_keys' => ['ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIIJTHJoJD0NjZ8J0bHbM7R6n0m2ZxW6k3uT2dNn1Y5pq me@laptop'],
            'should_start_on_completion' => true,
        ])
        ->assertAccepted();
    $deployment = $this->server->deployments()->sole();

    // Nothing to try again yet.
    $this->getJson("{$this->url}/deployment")->assertOk()->assertJsonPath('data.settings', null);

    $deployment->fail();

    $response = $this->getJson("{$this->url}/deployment")->assertOk();
    expect($response->json('data.settings.ssh_keys'))->toHaveCount(1)
        ->and($response->getContent())->not->toContain('Correct-Horse')
        ->and((string) DB::table('deployments')->value('context'))->not->toContain('Correct-Horse')->not->toContain('ssh-ed25519');
});

it('shows the settings only to people who may install, and the values only to who filled them in', function (): void {
    $colleague = subuser($this->server, [ServerPermission::SETTINGS_REINSTALL]);
    $deployment = installOf($this->server, [
        'status' => DeploymentStatus::FAILED,
        'context' => new InstallSettingsData(null, [], ['license_key' => 'AAAA-BBBB'])->toContext($this->owner),
    ]);
    $this->server->update(['lifecycle' => ServerLifecycle::INSTALL_FAILED]);
    $fields = fn (User $user) => $this->actingAs($user)->getJson("{$this->url}/deployment")->assertOk()->json('data.settings.provisioner_fields');

    expect($fields($this->owner))->toBe(['license_key' => 'AAAA-BBBB'])
        ->and($fields(subuser($this->server, [ServerPermission::POWER_START])))->toBeNull()
        ->and($fields($colleague))->toBe(['license_key' => null]);

    $deployment->update(['context' => new InstallSettingsData(null, [], ['license_key' => 'CCCC'])->toContext($colleague)]);
    expect($fields($colleague))->toBe(['license_key' => 'CCCC'])
        ->and($fields($this->owner))->toBe(['license_key' => null]);
});

it('gives a new owner nothing of what the previous one filled in', function (): void {
    $deployment = installOf($this->server, [
        'status' => DeploymentStatus::FAILED,
        'context' => [
            ...new InstallSettingsData(null, ['ssh-ed25519 AAAA me@laptop'], ['license_key' => 'AAAA-BBBB'])->toContext($this->owner),
            'other' => 'kept',
        ],
    ]);
    $this->server->update(['lifecycle' => ServerLifecycle::INSTALL_FAILED]);
    $newOwner = User::factory()->create();

    app(ServerOwnershipService::class)->transfer($this->server, $newOwner);

    $this->actingAs($newOwner)->getJson("{$this->url}/deployment")
        ->assertOk()
        ->assertJsonPath('data.status', 'failed')
        ->assertJsonPath('data.settings', null);
    expect($deployment->fresh()->context)->toBe(['other' => 'kept']);
});

it('forgets the settings and applies the speed limit once the install succeeds', function (): void {
    $deployment = installOf($this->server, ['context' => new InstallSettingsData(null, [], ['license_key' => 'AAAA'])->toContext($this->owner)]);

    app()->call([new CompleteDeploymentJob($deployment), 'handle']);

    expect($deployment->fresh()->context)->toBeNull()
        ->and($this->server->fresh()->lifecycle)->toBe(ServerLifecycle::READY);
    Queue::assertPushed(SyncServerRateLimitJob::class, 1);
});

it('leaves the tags of a server without a VM for its build', function (): void {
    app()->call([new SyncServerProxmoxTagsJob($this->server->id), 'handle']);

    Http::assertNothingSent();
});

it('knows whether the server runs when its install ends', function (bool $starts, PowerState $state): void {
    app()->call([new CompleteDeploymentJob(installOf($this->server, ['should_start_on_completion' => $starts])), 'handle']);

    expect(app(GuestStateCache::class)->stateFor($this->server->fresh()))->toBe($state);
})->with([[true, PowerState::RUNNING], [false, PowerState::STOPPED]]);

it('reports a failed install with what the server is now and why', function (): void {
    Webhook::create(['url' => 'https://hooks.example.test', 'events' => [WebhookEvents::SERVER_INSTALLATION_FAILED], 'secret' => Webhook::generateSecret()]);
    $deployment = installOf($this->server);
    $deployment->addSteps([
        ['name' => 'fetch-image', 'status' => DeploymentStatus::COMPLETED],
        ['name' => 'import-vm', 'status' => DeploymentStatus::FAILED, 'error_code' => 'storage_full', 'error_message' => 'no space left on device'],
    ]);

    $deployment->fail();

    $data = WebhookDelivery::query()->sole()->payload['data'];
    expect($data['server']['lifecycle'])->toBe('install_failed')
        ->and($data['deployment'])->toMatchArray([
            'status' => 'failed',
            'failed_step' => 'import-vm',
            'error_code' => 'storage_full',
            'error_message' => 'no space left on device',
        ]);
});

it('offers no group without anything to install', function (): void {
    $image = installableImage();
    ImageGroup::create(['name' => 'Empty']);

    $names = $this->actingAs($this->owner)->getJson("{$this->url}/settings/image-groups")->assertOk()->json('data.*.name');

    expect($names)->toBe([$image->group->name]);
});

/** Whether the queued jobs stop and delete a VM. */
function deletesVm(): bool
{
    return collect(Queue::pushedJobs())->flatten(1)->pluck('job')
        ->flatMap(fn (object $job) => [$job, ...array_map(unserialize(...), $job->chained ?? [])])
        ->contains(fn (object $job) => $job instanceof StopVmJob || $job instanceof DeleteVmJob);
}

it('deletes a server that never had a VM without asking for one', function (): void {
    Http::fake();

    $this->actingAs(admin())->deleteJson("/api/admin/servers/{$this->server->uuid}")->assertSuccessful();

    expect(deletesVm())->toBeFalse();
});

it('looks for a VM when an install from 5.x failed, which has no deployment', function (): void {
    Http::fake();
    $this->server->update(['lifecycle' => ServerLifecycle::INSTALL_FAILED]);

    $this->actingAs(admin())->deleteJson("/api/admin/servers/{$this->server->uuid}")->assertSuccessful();

    expect(deletesVm())->toBeTrue();
});

it('creates no VM for a server that is deleted while its image downloads', function (): void {
    Http::fake();
    $this->server->update(['lifecycle' => ServerLifecycle::INSTALLING]);
    $step = installOf($this->server)->addSteps([
        ['name' => 'fetch-image', 'status' => DeploymentStatus::RUNNING, 'started_at' => now()],
        ['name' => 'import', 'status' => DeploymentStatus::PENDING],
    ])[1];
    $this->actingAs(admin())->deleteJson("/api/admin/servers/{$this->server->uuid}")->assertSuccessful();
    expect(deletesVm())->toBeFalse();

    // The download is done before the row is gone.
    $job = (new ImportVmJob($step))->withFakeQueueInteractions();
    $job->chained = ['the next step'];
    app()->call([$job, 'handle']);

    expect($job->chained)->toBe([]);
    $job->assertNotFailed()->assertNotReleased();
    Http::assertNothingSent();
});

it('has a deletion look for the VM once its creation has started', function (): void {
    Http::fake(['*' => Http::response(['data' => null, 'message' => 'internal error'], 500)]);
    $this->server->update(['lifecycle' => ServerLifecycle::INSTALLING]);
    $step = installOf($this->server, ['image_version_id' => installableImage()->versions()->sole()->id])
        ->addSteps([['name' => 'import', 'status' => DeploymentStatus::PENDING]])[0];

    // The node doesn't take the create, or does and says nothing.
    expect(fn () => app()->call([(new ImportVmJob($step))->withFakeQueueInteractions(), 'handle']))->toThrow(Exception::class);

    $this->actingAs(admin())->deleteJson("/api/admin/servers/{$this->server->uuid}")->assertSuccessful();

    expect(deletesVm())->toBeTrue();
});

it('saves the hostname of a server that has no VM, and does not migrate it', function (): void {
    Http::fake();
    $this->actingAs(admin());

    $this->patchJson("/api/admin/servers/{$this->server->uuid}", [
        'name' => 'renamed', 'hostname' => 'new.example.com', 'user_id' => $this->owner->id, 'external_id' => null,
    ])->assertOk();
    $this->getJson("/api/admin/servers/{$this->server->uuid}/migration")
        ->assertConflict()->assertJsonPath('code', 'server_without_os');

    expect($this->server->fresh()->only('name', 'hostname'))->toBe(['name' => 'renamed', 'hostname' => 'new.example.com']);
    Http::assertNothingSent();
});

it('gives up on a rebuild and a deletion whose jobs are gone', function (DeploymentType $type, ServerLifecycle $busy, ServerLifecycle $after): void {
    $this->server->update(['lifecycle' => $busy]);
    $deployment = installOf($this->server, ['type' => $type, 'started_at' => now()->subDays(2), 'requested_at' => now()->subDays(2)]);

    $this->artisan('maintenance:prune-deployments')->assertSuccessful();

    expect($deployment->fresh()->status)->toBe(DeploymentStatus::FAILED)
        ->and($this->server->fresh()->lifecycle)->toBe($after);
})->with([
    'a rebuild that was still downloading' => [DeploymentType::REINSTALL, ServerLifecycle::INSTALLING, ServerLifecycle::READY],
    'a first install' => [DeploymentType::INSTALL, ServerLifecycle::INSTALLING, ServerLifecycle::INSTALL_FAILED],
    'a deletion' => [DeploymentType::DELETE, ServerLifecycle::DELETING, ServerLifecycle::DELETION_FAILED],
]);
