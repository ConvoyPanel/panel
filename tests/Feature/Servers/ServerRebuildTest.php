<?php

use App\Enums\Server\ServerLifecycle;
use App\Jobs\Server\ConfigureVmJob;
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

it('clears the SSH keys when it is sent an empty list', function () {
    rebuild($this->user, $this->server->uuid, ['ssh_keys' => []]);

    expect(chainedJobs()->contains(fn (object $job) => $job instanceof UpdateSshKeysJob))->toBeFalse();
});

it('has nothing to keep on a server that was never installed', function () {
    $this->server->update(['lifecycle' => ServerLifecycle::DEFERRED_OS_SELECTION]);

    rebuild($this->user, $this->server->uuid);

    Http::assertNotSent(fn (Request $request) => str_ends_with($request->url(), '/config'));
});

it('gives the new guest the nameservers it was handed rather than the node\'s', function () {
    $this->server->node->update(['nameservers' => ['1.1.1.1']]);

    app(VmSyncService::class)->handle($this->server->refresh(), freshGuest: true, nameservers: ['9.9.9.9']);

    Http::assertSent(fn (Request $request) => $request->method() === 'PUT'
        && ($request->data()['nameserver'] ?? null) === '9.9.9.9');
});
