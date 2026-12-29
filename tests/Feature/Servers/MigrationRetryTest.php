<?php

use App\Enums\Server\DeploymentStatus;
use App\Enums\Server\DeploymentType;
use App\Enums\Server\ProgressMode;
use App\Exceptions\Proxmox\RequestException;
use App\Exceptions\Service\Anchor\AnchorRequestException;
use App\Jobs\Middleware\GiveUpOnFailure;
use App\Jobs\Server\MigrateVmJob;
use App\Jobs\Server\RestartSourceGuestJob;
use App\Models\Node;
use App\Models\Server;
use App\Support\Jobs\TransientFailure;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Support\Facades\Http;

/*
 * When a step that polls a node for hours is tried again, how often, and when
 * it is given up on.
 */

beforeEach(function () {
    $this->server = Server::factory()->create(['smbios_uuid' => FIXTURE_GUEST_UUID]);
    $this->deployment = $this->server->deployments()->create([
        'type' => DeploymentType::MIGRATE,
        'status' => DeploymentStatus::RUNNING,
        'should_start_on_completion' => false,
        'requested_at' => now(),
    ]);
    // It ran, so it was shut down first.
    $this->step = $this->deployment->addSteps(array_map(fn (string $name): array => [
        'name' => $name,
        'status' => DeploymentStatus::PENDING,
        'progress_mode' => ProgressMode::INDETERMINATE,
    ], ['stop-vm', 'migrate-vm']))[1];
    $this->job = (new MigrateVmJob($this->step, $this->server->node_id, true))->withFakeQueueInteractions();
});

/** One attempt at a job whose work fails with this, or works when it is null. */
function attempt(object $job, ?Throwable $failure): void
{
    try {
        (new GiveUpOnFailure(minutes: 10))->handle($job, fn () => $failure === null ? null : throw $failure);
    } catch (Throwable $thrown) {
        expect($thrown)->toBe($failure);
    }
}

function proxmoxError(int $status, string $message): RequestException
{
    return new RequestException(new Response(new PsrResponse($status, [], json_encode(['message' => $message]))));
}

it('fails at once when the node gave a final answer', function () {
    attempt($this->job, new RuntimeException('Proxmox could not migrate this guest: storage error'));

    $this->job->assertFailedWith(new RuntimeException('Proxmox could not migrate this guest: storage error'));
});

it('retries a node that is out of reach for ten minutes, counted from the last attempt that worked', function () {
    $down = new ConnectionException('cURL error 28: Connection timed out');

    attempt($this->job, $down);
    $this->travel(9)->minutes();
    attempt($this->job, $down);
    attempt($this->job, null);
    $this->travel(9)->minutes();
    attempt($this->job, $down);
    $this->travel(9)->minutes();
    attempt($this->job, $down);
    $this->job->assertNotFailed();

    $this->travel(1)->minutes();
    attempt($this->job, $down);
    $this->job->assertFailedWith($down);
});

it('follows a move for a day, which is what terabytes take', function () {
    $this->freezeTime();

    expect($this->job->retryUntil()->equalTo(now()->addDay()))->toBeTrue();
});

it('waits between attempts', function () {
    expect($this->job->backoff())->toBe([5, 15, 30]);
});

it('stores what the last attempt failed with when the queue gives up first', function () {
    attempt($this->job, new ConnectionException('Failed to connect to pve1 port 8006'));

    $this->job->failed(new MaxAttemptsExceededException('App\Jobs\Server\MigrateVmJob has been attempted too many times.'));

    expect($this->step->fresh())
        ->status->toBe(DeploymentStatus::FAILED)
        ->error_message->toContain('Failed to connect to pve1');
});

it('tells a condition that passes from an answer', function (Closure $exception, bool $isTransient) {
    expect(TransientFailure::is($exception()))->toBe($isTransient);
})->with([
    'the node is down' => [fn (): ConnectionException => new ConnectionException('timed out'), true],
    'the cluster lost quorum' => [fn (): RequestException => proxmoxError(500, 'cluster not ready - no quorum?'), true],
    'a cluster member is out of reach' => [fn (): RequestException => proxmoxError(595, 'Connection refused'), true],
    'the guest is locked' => [fn (): RequestException => proxmoxError(500, 'VM is locked (backup)'), true],
    'the target left the cluster' => [fn (): RequestException => proxmoxError(500, "no such cluster node 'pve2'"), false],
    'a bad parameter' => [fn (): RequestException => proxmoxError(400, 'Parameter verification failed.'), false],
    'Anchor is down' => [fn (): AnchorRequestException => new AnchorRequestException('Could not reach Anchor', previous: new ConnectionException), true],
    'Anchor is starting' => [fn (): AnchorRequestException => new AnchorRequestException('refused', 503), true],
    'Anchor lost the job' => [fn (): AnchorRequestException => new AnchorRequestException('no such template job', 404), false],
    'Anchor was never enrolled' => [fn (): AnchorRequestException => new AnchorRequestException('no address or key'), false],
    'the export failed' => [fn (): RuntimeException => new RuntimeException('vzdump exited 1'), false],
]);

/** The guest's node, answering with this power state. */
function fakePowerState(string $status): void
{
    Http::fake([
        '*/status/current' => Http::response(['data' => ['status' => $status, 'uptime' => 0, 'cpu' => 0, 'maxmem' => 1024, 'mem' => 0]]),
        '*/config' => Http::response(serverConfigFixture()),
        '*' => Http::response(['data' => 'dummy-upid']),
    ]);
}

it('starts the guest again after a failed migration, once its node answers', function () {
    fakePowerState('stopped');

    app()->call([new RestartSourceGuestJob($this->deployment->id, $this->server->node_id), 'handle']);

    Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/status/start'));
});

it('has a server that was suspended during the move start once that is lifted', function () {
    fakePowerState('stopped');
    // It was off by then, for the move.
    $this->server->update(['suspended_at' => now(), 'is_started_on_unsuspend' => false]);

    app()->call([new RestartSourceGuestJob($this->deployment->id, $this->server->node_id), 'handle']);

    expect($this->server->fresh()->is_started_on_unsuspend)->toBeTrue();
});

it('leaves the guest alone when it was off before, or something happened to the server since', function (Closure $change) {
    fakePowerState('stopped');
    $nodeId = $this->server->node_id;
    $change($this->server);

    app()->call([new RestartSourceGuestJob($this->deployment->id, $nodeId), 'handle']);

    Http::assertNotSent(fn ($request): bool => str_ends_with($request->url(), '/status/start'));
})->with([
    'it was off' => [fn (Server $server) => $server->deployments()->sole()->steps()->where('name', 'stop-vm')->delete()],
    'it was suspended' => [fn (Server $server) => $server->update(['suspended_at' => now()])],
    'it moved' => [fn (Server $server) => $server->update(['node_id' => Node::factory()->create()->id])],
    'it was rebuilt' => [fn (Server $server) => $server->deployments()->create([
        'type' => DeploymentType::REINSTALL,
        'status' => DeploymentStatus::RUNNING,
        'should_start_on_completion' => true,
        'requested_at' => now(),
    ])],
]);
