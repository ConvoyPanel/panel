<?php

use App\Jobs\Server\ReplaceImageJob;
use App\Models\Backup;
use App\Models\Server;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

// Throwaway keys made with ssh-keygen, and the fingerprints `ssh-keygen -l` printed for them.
const HOST_KEY_ED25519 = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIP1vFWsSen5FX4a/2p1vDsxDM6/D+YXymHqaMSsRdHcT';
const HOST_KEY_ED25519_FINGERPRINT = 'SHA256:I1QK8qn9TGsbxuJmIH2Ss1P8UJOy3+nJFA0h/Ai9JtQ';
const HOST_KEY_ECDSA = 'ecdsa-sha2-nistp256 AAAAE2VjZHNhLXNoYTItbmlzdHAyNTYAAAAIbmlzdHAyNTYAAABBBCRKhcea98q0ab992AkUGe4cJRV7OHoJ+8cOl39mLXj6e5TMI7Pp9N5Pjd0dOiG3dPR6tH+zLaL4G8kKmfpDNMA=';
const HOST_KEY_ECDSA_FINGERPRINT = 'SHA256:cCh+eMk+kbCBvBfDWo3hev9329oqafKShKLN1MmPi3E';
const HOST_KEY_RSA = 'ssh-rsa AAAAB3NzaC1yc2EAAAADAQABAAABgQDuZOxXIKQkqqdNISzaRgctuD7uub7joKxZW3UF6wD422Kusmac8Tv9IijfdO2Y+NGU0E1gZZNHWciHYroPKoeo4+Qu/Z9zCh01UELBmfA5XHTNKR3netmqt+2DiZouUIcfRJcA/lVnECZWfRQ1Mfd8RvVqD/fBxQJR3evGpvS2GSy/QLz4OzZtAy/xi8odupxDM1eJktl3AFcezpyJnSYypENSaF4egJI9jxfWnU8j0wCWcuTvROksHW5L6sPVPLnjKUB53sgKIcAsNpPpuWJauW7afFtarMxD6st63PBVHzFMN4RrPYyAgPovF77h7nLC8Rf7KIBBM8XemHK/Ykh0ArLBeZ/lU7dJ6Yx5bJJ8MZT+GojSWSkLjJXnPqxqhW3IBl7xJJocXnsaJfkNio0vI6/3omADrfcAGk/RWILe+3YSQ2+a/6h8OiwAwsAY+4H+2WOGX7gOYkypaLNNLxCPRuf5JeMToI+0/DL77WVqb8/F1iMh5gLJy/eItrBs9Y8=';
const HOST_KEY_RSA_FINGERPRINT = 'SHA256:OeDADjzP5xPltML6h+7zQ/ma5VHpQuIHYNiABusH8OA';

/** The `file` a recorded `agent/file-read` asked for. */
function hostKeyFileRequested(Request $request): ?string
{
    parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

    return isset($query['file']) && is_string($query['file']) ? $query['file'] : null;
}

/**
 * Proxmox answering `agent/file-read` for a guest holding these files, by file name. Any other
 * file answers the way PVE 9 reported a missing one on a real Ubuntu 24.04 guest.
 *
 * @param  array<string, string>  $files
 */
function fakeGuestFiles(array $files): void
{
    fakeProxmox(['*/agent/file-read*' => function (Request $request) use ($files) {
        $path = (string) hostKeyFileRequested($request);
        $name = basename(str_replace('\\', '/', $path));

        if (isset($files[$name])) {
            return Http::response(['data' => ['content' => $files[$name], 'bytes-read' => strlen($files[$name])]]);
        }

        return Http::response(['data' => null, 'message' => "Agent error: failed to open file '{$path}' (mode: 'r'): No such file or directory\n"], 500);
    }]);
}

/** Every `agent/file-read` answering with this Proxmox error. */
function fakeFileReadError(string $message): void
{
    fakeProxmox(['*/agent/file-read*' => Http::response(['data' => null, 'message' => $message], 500)]);
}

function getHostKeys(Server $server, $user = null)
{
    return test()->actingAs($user ?? $server->user)->getJson("/api/client/v1/servers/{$server->uuid}/host-keys");
}

it('reads the host keys through the guest agent and keeps them', function (): void {
    fakeGuestFiles([
        'ssh_host_ed25519_key.pub' => HOST_KEY_ED25519." root@web-01\n",
        'ssh_host_ecdsa_key.pub' => HOST_KEY_ECDSA." root@web-01\n",
        'ssh_host_rsa_key.pub' => HOST_KEY_RSA." root@web-01\n",
    ]);
    [, , $server] = createServerModel();

    getHostKeys($server)
        ->assertOk()
        ->assertJsonPath('data.failure', null)
        ->assertJsonPath('data.keys.0.type', 'ed25519')
        ->assertJsonPath('data.keys.0.bits', 256)
        ->assertJsonPath('data.keys.0.fingerprint', HOST_KEY_ED25519_FINGERPRINT)
        ->assertJsonPath('data.keys.0.public_key', HOST_KEY_ED25519)
        ->assertJsonPath('data.keys.1.type', 'ecdsa')
        ->assertJsonPath('data.keys.1.fingerprint', HOST_KEY_ECDSA_FINGERPRINT)
        ->assertJsonPath('data.keys.2.type', 'rsa')
        ->assertJsonPath('data.keys.2.bits', 3072)
        ->assertJsonPath('data.keys.2.fingerprint', HOST_KEY_RSA_FINGERPRINT);

    Http::assertSent(fn (Request $request) => hostKeyFileRequested($request) === '/etc/ssh/ssh_host_ed25519_key.pub');

    $server->refresh();
    expect($server->host_keys)->toBe([HOST_KEY_ED25519, HOST_KEY_ECDSA, HOST_KEY_RSA])
        ->and($server->host_keys_fetched_at)->not->toBeNull();
});

it('leaves out a key type the guest has no file for', function (): void {
    fakeGuestFiles(['ssh_host_ed25519_key.pub' => HOST_KEY_ED25519."\n"]);
    [, , $server] = createServerModel();

    getHostKeys($server)
        ->assertOk()
        ->assertJsonCount(1, 'data.keys')
        ->assertJsonPath('data.keys.0.type', 'ed25519');
});

it('leaves out a file that is not a key of its type', function (): void {
    fakeGuestFiles([
        'ssh_host_ed25519_key.pub' => HOST_KEY_ED25519."\n",
        // An RSA key in the ECDSA file, and nonsense in the RSA one.
        'ssh_host_ecdsa_key.pub' => HOST_KEY_RSA."\n",
        'ssh_host_rsa_key.pub' => "not a key\n",
    ]);
    [, , $server] = createServerModel();

    getHostKeys($server)
        ->assertOk()
        ->assertJsonCount(1, 'data.keys');
});

it('says when a guest that answers has no host keys', function (): void {
    fakeGuestFiles([]);
    [, , $server] = createServerModel();

    getHostKeys($server)
        ->assertOk()
        ->assertJsonCount(0, 'data.keys')
        ->assertJsonPath('data.failure', null);
});

it('reads a Windows guest from ProgramData', function (): void {
    fakeGuestFiles(['ssh_host_ed25519_key.pub' => HOST_KEY_ED25519."\r\n"]);
    [, , $server] = createServerModel();
    $image = installableImage();
    $image->update(['name' => 'Windows Server 2025', 'ostype' => 'win11']);
    $server->update(['image_definition_id' => $image->id]);

    getHostKeys($server)
        ->assertOk()
        ->assertJsonPath('data.keys.0.fingerprint', HOST_KEY_ED25519_FINGERPRINT);

    Http::assertSent(fn (Request $request) => hostKeyFileRequested($request) === 'C:\\ProgramData\\ssh\\ssh_host_ed25519_key.pub');
});

it('shows the keys from the last read while the server is off', function (): void {
    fakeFileReadError("VM 100 is not running\n");
    [, , $server] = createServerModel();
    $server->update(['host_keys' => [HOST_KEY_ED25519], 'host_keys_fetched_at' => '2026-12-12 09:30:00']);

    getHostKeys($server)
        ->assertOk()
        ->assertJsonPath('data.failure', 'server_stopped')
        ->assertJsonPath('data.keys.0.fingerprint', HOST_KEY_ED25519_FINGERPRINT)
        ->assertJsonPath('data.fetched_at', '2026-12-12T09:30:00+00:00');

    expect($server->refresh()->host_keys)->toBe([HOST_KEY_ED25519]);
});

it('says why nothing could be read', function (string $message, string $failure): void {
    fakeFileReadError($message);
    [, , $server] = createServerModel();

    getHostKeys($server)
        ->assertOk()
        ->assertJsonCount(0, 'data.keys')
        ->assertJsonPath('data.fetched_at', null)
        ->assertJsonPath('data.failure', $failure);
})->with([
    'agent not running' => ["QEMU guest agent is not running\n", 'agent_unavailable'],
    'agent off in the config' => ["No QEMU guest agent configured\n", 'agent_unavailable'],
    'agent timing out' => ["VM 100 qga command 'guest-file-open' failed - got timeout\n", 'agent_unavailable'],
    // RHEL ships qemu-guest-agent with the guest-file-* commands disabled; this is a CentOS 8 guest's answer.
    'file reads disabled' => ["Agent error: The command guest-file-open has been disabled for this instance\n", 'file_reads_blocked'],
]);

it('lets a sub-user with no permissions read them', function (): void {
    fakeGuestFiles(['ssh_host_ed25519_key.pub' => HOST_KEY_ED25519."\n"]);
    [, , $server] = createServerModel();

    getHostKeys($server, subuser($server, []))
        ->assertOk()
        ->assertJsonPath('data.keys.0.fingerprint', HOST_KEY_ED25519_FINGERPRINT);
});

it('forgets the keys when the server is rebuilt', function (): void {
    fakeProxmox();
    Queue::fake();
    [$user, , $server] = createServerModel();
    $server->update(['host_keys' => [HOST_KEY_ED25519], 'host_keys_fetched_at' => now()]);

    $this->actingAs($user)->withSession(confirmedSession())
        ->postJson("/api/client/v1/servers/{$server->uuid}/settings/reinstall", [
            'image_uuid' => installableImage()->uuid,
            'account_password' => 'Correct-Horse-9',
            'should_start_on_completion' => true,
        ])
        ->assertSuccessful();

    // Once the old system is gone.
    app()->call([new ReplaceImageJob($server->deployments()->sole()), 'handle']);

    $server->refresh();
    expect($server->host_keys)->toBeNull()
        ->and($server->host_keys_fetched_at)->toBeNull();
});

it('forgets the keys when a backup is restored', function (): void {
    Http::fake([
        '*/status/current' => Http::response(
            file_get_contents(base_path('tests/Fixtures/Repositories/Server/GetStoppedServerStatusData.json')),
            200,
        ),
        ...fakeRestorePreflight(),
        '*' => Http::response(['data' => 'dummy-upid'], 200),
    ]);
    Queue::fake();
    [$user, , $server] = createServerModel();
    $server->update(['host_keys' => [HOST_KEY_ED25519], 'host_keys_fetched_at' => now()]);
    $backup = Backup::factory()->create(['is_locked' => false, 'server_id' => $server->id, 'storage_id' => $server->storage_id]);

    $this->actingAs($user)
        ->postJson("/api/client/v1/servers/{$server->uuid}/backups/{$backup->uuid}/restore")
        ->assertNoContent();

    expect($server->refresh()->host_keys)->toBeNull();
});
