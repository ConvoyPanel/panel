<?php

use App\Enums\Server\ServerLifecycle;
use App\Jobs\Server\SyncServerRateLimitJob;
use App\Models\Server;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    [, $this->node, $this->server] = createServerModel();

    $this->save = fn (array $changes) => $this->actingAs(admin())
        ->patchJson("/api/admin/servers/{$this->server->uuid}/settings/build", [
            'cpu' => $this->server->cpu,
            'memory' => $this->server->memory,
            'disk' => $this->server->disk,
            'backup_count_limit' => $this->server->backup_count_limit,
            'backup_size_limit' => $this->server->backup_size_limit,
            'bandwidth_limit' => $this->server->bandwidth_limit,
            ...$changes,
        ]);
});

/** Proxmox reading the guest's config as usual and refusing every change to it. */
function refusingProxmox(string $message): void
{
    fakeProxmox([
        '*/firewall/ipset' => Http::response(['data' => []]),
        '*/config' => fn (Request $request) => $request->method() === 'GET'
            ? Http::response(serverConfigFixture())
            // Proxmox puts its error in the reason phrase as well, and Http::response() can't.
            : Create::promiseFor(new PsrResponse(500, [], json_encode(['data' => null, 'message' => $message]), '1.1', trim($message))),
    ]);
}

it('saves nothing when Proxmox refuses the change, and says why', function (string $refusal, string $message) {
    refusingProxmox($refusal);

    ($this->save)(['cpu' => $this->server->cpu + 1])
        ->assertServiceUnavailable()
        ->assertJsonPath('code', 'server_build_not_saved')
        ->assertJsonPath('message', $message);

    expect($this->server->fresh()->cpu)->toBe($this->server->cpu);
})->with([
    'locked' => [
        "VM is locked (backup)\n",
        'Nothing was saved because the server is busy with another task on its node, such as a backup. Try again when it finishes.',
    ],
    'anything else' => [
        "MAX 4 vcpus allowed per VM on this node\n",
        'Nothing was saved because Proxmox refused the change: MAX 4 vcpus allowed per VM on this node',
    ],
]);

it('saves a limit only the panel reads without asking the node', function () {
    fakeProxmox();

    ($this->save)(['bandwidth_limit' => 5 * 1024 ** 4])->assertOk();

    Http::assertNothingSent();
    expect($this->server->fresh()->bandwidth_limit)->toBe(5 * 1024 ** 4);
});

it('saves the limits of a server with no guest without asking the node', function () {
    $this->server->update(['lifecycle' => ServerLifecycle::DEFERRED_OS_SELECTION]);

    ($this->save)(['cpu' => $this->server->cpu + 1])->assertOk();

    Http::assertNothingSent();
    expect($this->server->fresh()->cpu)->toBe($this->server->cpu + 1);
});

it('takes no more vCPUs than the node has threads', function () {
    fakeProxmox(['*/firewall/ipset' => Http::response(['data' => []])]);
    $this->node->update(['cpu_count' => 4, 'cpu_overallocate' => null, 'display_name' => 'us-west']);

    ($this->save)(['cpu' => 5])->assertJsonValidationErrors([
        'cpu' => 'us-west has 4 CPU threads, so a server there can have at most 4 vCPUs.',
    ]);

    // One that already has more can still change, and shrink.
    $this->server->update(['cpu' => 8]);
    ($this->save)(['cpu' => 8, 'bandwidth_limit' => 5])->assertOk();
    ($this->save)(['cpu' => 6])->assertOk();
});

it('gives a server at least 128 MiB of memory', function () {
    fakeProxmox(['*/firewall/ipset' => Http::response(['data' => []])]);

    ($this->save)(['memory' => 127 * 1024 ** 2])->assertJsonValidationErrors([
        'memory' => 'A server needs at least 128 MiB of memory.',
    ]);
    ($this->save)(['memory' => 128 * 1024 ** 2])->assertOk();
});

it('applies a new speed limit or quota right away', function (array $changes, bool $isApplied) {
    fakeProxmox(['*/firewall/ipset' => Http::response(['data' => []])]);

    ($this->save)($changes)->assertOk();

    $isApplied ? Queue::assertPushed(SyncServerRateLimitJob::class) : Queue::assertNotPushed(SyncServerRateLimitJob::class);
})->with([
    'speed limit' => [['speed_limit' => 5_000_000], true],
    'quota' => [['bandwidth_limit' => 5 * 1024 ** 4], true],
    'backups' => [['backup_count_limit' => 9], false],
]);

it('checks the node\'s memory only when a server is given more', function () {
    fakeProxmox(['*/firewall/ipset' => Http::response(['data' => []])]);
    // Two servers with 4 GiB each on a node with 6 GiB, which it can hand out once.
    $this->node->update(['memory' => 6 * 1024 ** 3, 'memory_overallocate' => 0]);
    $this->server->update(['memory' => 4 * 1024 ** 3]);
    Server::factory()->create(['node_id' => $this->node->id, 'memory' => 4 * 1024 ** 3]);

    ($this->save)(['cpu' => $this->server->cpu + 1])->assertOk();
    ($this->save)(['memory' => 2 * 1024 ** 3])->assertOk();
    $this->server->refresh();
    ($this->save)(['memory' => 3 * 1024 ** 3])
        ->assertJsonValidationErrors(['memory' => 'The node has handed out all the memory its overallocation allows.']);
});

it('grows a disk to a whole number of GiB', function () {
    // What an imported disk can be, which saving anything else must not refuse.
    $imported = 10 * 1024 ** 3 + 512 * 1024 ** 2;
    $this->server->update(['disk' => $imported]);
    fakeProxmox();

    ($this->save)(['disk' => $imported])->assertOk();
    ($this->save)(['disk' => $imported + 1024 ** 2])->assertUnprocessable()->assertJsonValidationErrors('disk');
});
