<?php

use App\Enums\Server\DeploymentStatus;
use App\Enums\Server\DeploymentType;
use App\Enums\Server\ServerLifecycle;
use App\Jobs\Server\ConfigureVmJob;
use App\Jobs\Server\ReplaceImageJob;
use App\Jobs\Server\UpdateSshKeysJob;
use App\Models\User;
use App\Services\Servers\VmSyncService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

const KEPT_KEY = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIIJTHJoJD0NjZ8J0bHbM7R6n0m2ZxW6k3uT2dNn1Y5pq me@laptop';

/** The jobs of the one chain that was dispatched, in order. */
function chainedJobs(): Collection
{
    return collect(Queue::pushedJobs())
        ->flatten(1)
        ->map(fn (array $pushed) => $pushed['job'])
        ->filter(fn (object $job) => ($job->chained ?? []) !== [])
        ->flatMap(fn (object $job) => [$job, ...array_map(unserialize(...), $job->chained)]);
}

/** @param array<string, mixed> $body */
function rebuild(User $user, string $uuid, array $body = []): void
{
    test()->actingAs($user)
        ->withSession(confirmedSession())
        ->postJson("/api/client/servers/{$uuid}/settings/reinstall", [
            'image_uuid' => installableImage()->uuid,
            'account_password' => 'Correct-Horse-9!',
            'should_start_on_completion' => true,
            ...$body,
        ])
        ->assertNoContent();
}

beforeEach(function () {
    [$this->user, , $this->server] = createServerModel();
    fakeProxmox(['*/firewall/ipset*' => Http::response(['data' => []]), '*/config' => Http::response(serverConfigFixture([
        'sshkeys' => rawurlencode(KEPT_KEY),
        'nameserver' => '9.9.9.9 149.112.112.112',
    ]))]);
});

it('keeps the SSH keys and nameservers of the guest it replaces', function () {
    rebuild($this->user, $this->server->uuid);

    $jobs = chainedJobs();

    expect($jobs->firstWhere(fn (object $job) => $job instanceof UpdateSshKeysJob)?->keys)->toBe(KEPT_KEY)
        ->and($jobs->firstWhere(fn (object $job) => $job instanceof ConfigureVmJob)->nameservers)
        ->toBe(['9.9.9.9', '149.112.112.112']);
});

it('hands the kept SSH keys to another try when the rebuild fails', function () {
    rebuild($this->user, $this->server->uuid);

    $this->server->deployments()->sole()->fail(ServerLifecycle::INSTALL_FAILED);

    $this->getJson("/api/client/servers/{$this->server->uuid}/deployment")
        ->assertOk()
        ->assertJsonPath('data.settings.sshKeys', [KEPT_KEY]);
});

it('clears the SSH keys when it is sent an empty list', function () {
    rebuild($this->user, $this->server->uuid, ['ssh_keys' => []]);

    expect(chainedJobs()->contains(fn (object $job) => $job instanceof UpdateSshKeysJob))->toBeFalse();
});

it('has nothing to keep on a server that was never installed', function () {
    $this->server->forceFill(['smbios_uuid' => null, 'lifecycle' => ServerLifecycle::DEFERRED_OS_SELECTION])->save();

    rebuild($this->user, $this->server->uuid);

    Http::assertNotSent(fn (Request $request) => str_ends_with($request->url(), '/config'));
});

it('gives the new guest the nameservers it was handed rather than the node\'s', function () {
    $this->server->node->update(['nameservers' => ['1.1.1.1']]);

    app(VmSyncService::class)->handle($this->server->refresh(), freshGuest: true, nameservers: ['9.9.9.9']);

    Http::assertSent(fn (Request $request) => $request->method() === 'PUT'
        && ($request->data()['nameserver'] ?? null) === '9.9.9.9');
});

/** @return list<string> */
function chainedNames(): array
{
    return chainedJobs()->map(fn (object $job) => class_basename($job))->all();
}

it('downloads the image before it touches the old server', function () {
    $this->server->forceFill(['host_keys' => [['type' => 'ed25519']]])->save();
    $old = $this->server->image_definition_id;

    rebuild($this->user, $this->server->uuid);

    expect(chainedNames())->toBe([
        'FetchImageJob', 'StopVmJob', 'DeleteVmJob', 'ReplaceImageJob', 'ImportVmJob', 'ConfigureVmJob',
        'UpdatePasswordJob', 'UpdateSshKeysJob', 'SendPowerCommandJob', 'CompleteDeploymentJob',
    ])
        ->and($this->server->deployments()->sole())
        ->type->toBe(DeploymentType::REINSTALL)
        // Set by the request, not by a job that can get lost.
        ->status->toBe(DeploymentStatus::RUNNING)
        // It still runs its old system.
        ->and($this->server->fresh())
        ->image_definition_id->toBe($old)
        ->host_keys->not->toBeNull();

    $deployment = $this->server->deployments()->sole();
    app()->call([new ReplaceImageJob($deployment), 'handle']);

    expect($this->server->fresh())
        ->image_definition_id->toBe($deployment->image_definition_id)
        ->host_keys->toBeNull();
});

it('leaves the server as it was when the rebuild fails before the old one is deleted', function (string $step, ServerLifecycle $lifecycle) {
    rebuild($this->user, $this->server->uuid);

    $deployment = $this->server->deployments()->sole();
    $deployment->steps()->where('name', $step)->sole()->markRunning();
    $deployment->fail();

    expect($this->server->fresh()->lifecycle)->toBe($lifecycle)
        ->and($deployment->fresh()->status)->toBe(DeploymentStatus::FAILED);
})->with([
    'downloading' => ['fetch-image', ServerLifecycle::READY],
    'stopping' => ['stop-vm', ServerLifecycle::READY],
    'deleting' => ['delete-vm', ServerLifecycle::INSTALL_FAILED],
]);

it('stops and deletes nothing on a first install', function () {
    $this->server->forceFill(['smbios_uuid' => null, 'lifecycle' => ServerLifecycle::DEFERRED_OS_SELECTION])->save();

    rebuild($this->user, $this->server->uuid);

    $deployment = $this->server->deployments()->sole();

    expect(chainedNames())->toContain('ImportVmJob')->not->toContain('StopVmJob')->not->toContain('DeleteVmJob')
        ->and($deployment->type)->toBe(DeploymentType::INSTALL)
        ->and($deployment->steps()->pluck('name')->first())->toBe('fetch-image')
        ->and($this->server->fresh()->image_definition_id)->toBe($deployment->image_definition_id);

    // Its download fails, and it is tried again from the page that says so.
    $deployment->fail();
    expect($this->server->fresh()->lifecycle)->toBe(ServerLifecycle::INSTALL_FAILED);

    rebuild($this->user, $this->server->uuid);

    expect($this->server->deployments()->latest('id')->first()->steps()->pluck('name'))->not->toContain('delete-vm');
});

it('clears away what a failed install left', function () {
    $this->server->forceFill(['smbios_uuid' => null, 'lifecycle' => ServerLifecycle::DEFERRED_OS_SELECTION])->save();
    rebuild($this->user, $this->server->uuid);

    $deployment = $this->server->deployments()->sole();
    $deployment->steps()->where('name', 'import')->sole()->markRunning();
    $this->server->forceFill(['smbios_uuid' => FIXTURE_GUEST_UUID])->save();
    $deployment->fail();

    rebuild($this->user, $this->server->uuid);

    expect($this->server->deployments()->latest('id')->first()->steps()->pluck('name'))->toContain('delete-vm');
});

it('refuses a second install while the first one runs', function () {
    $this->server->update(['lifecycle' => ServerLifecycle::DEFERRED_OS_SELECTION]);
    rebuild($this->user, $this->server->uuid);
    $name = $this->server->deployments()->sole()->imageDefinition->name;

    $this->actingAs($this->user)
        ->postJson("/api/client/servers/{$this->server->uuid}/settings/reinstall", [
            'image_uuid' => installableImage()->uuid,
            'account_password' => 'Correct-Horse-9!',
            'should_start_on_completion' => true,
        ])
        ->assertConflict()
        ->assertJsonPath('code', 'server_installing')
        ->assertJsonPath('message', "{$name} is already being installed on this server.");

    expect($this->server->deployments()->count())->toBe(1);
});

it('refuses to rebuild a server whose node is away', function () {
    $this->server->node->update(['cluster_id' => null]);
    fakeProxmox(['*' => Http::failedConnection()]);

    $this->actingAs($this->user)->withSession(confirmedSession())
        ->postJson("/api/client/servers/{$this->server->uuid}/settings/reinstall", [
            'image_uuid' => installableImage()->uuid,
            'account_password' => 'Correct-Horse-9!',
            'should_start_on_completion' => true,
        ])
        ->assertServerError();

    expect($this->server->fresh()->lifecycle)->toBe(ServerLifecycle::READY)
        ->and($this->server->deployments()->count())->toBe(0);
});
