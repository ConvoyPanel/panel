<?php

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

const LAPTOP_KEY = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIP1vFWsSen5FX4a/2p1vDsxDM6/D+YXymHqaMSsRdHcT me@laptop';
const OLD_KEY = 'ecdsa-sha2-nistp256 AAAAE2VjZHNhLXNoYTItbmlzdHAyNTYAAAAIbmlzdHAyNTYAAABBBCRKhcea98q0ab992AkUGe4cJRV7OHoJ+8cOl39mLXj6e5TMI7Pp9N5Pjd0dOiG3dPR6tH+zLaL4G8kKmfpDNMA= me@old-laptop';

beforeEach(function (): void {
    Sleep::fake();
    [$this->user, $this->node, $this->server] = createServerModel();
    $this->url = "/api/client/v1/servers/{$this->server->uuid}/settings/auth";
    $this->save = fn (string $keys) => $this->actingAs($this->user)
        ->putJson($this->url, ['type' => 'ssh_keys', 'ssh_keys' => $keys]);
});

/** @param array<string, mixed> $overrides */
function guestWithKeys(array $overrides = []): void
{
    fakeProxmox($overrides + ['*/config' => Http::response(serverConfigFixture([
        'sshkeys' => rawurlencode(LAPTOP_KEY."\n".OLD_KEY),
        'ciuser' => 'admin',
    ]))]);
}

it('lists the keys the guest has and the account they sign in to', function (): void {
    guestWithKeys();

    $this->actingAs($this->user)->getJson($this->url)
        ->assertOk()
        ->assertJsonPath('data.ssh_keys', [LAPTOP_KEY, OLD_KEY])
        ->assertJsonPath('data.username', 'admin');
});

it('takes a removed key out of the guest through its agent', function (): void {
    guestWithKeys([
        '*/agent/exec' => Http::response(['data' => ['pid' => 42]]),
        '*/agent/exec-status*' => Http::response(['data' => ['exited' => 1, 'exitcode' => 0]]),
    ]);

    ($this->save)(LAPTOP_KEY)->assertOk()->assertJsonPath('data.is_removed_from_guest', true);

    Http::assertSent(fn (Request $request) => $request->method() === 'PUT'
        && ($request->data()['sshkeys'] ?? null) === rawurlencode(LAPTOP_KEY));
    // Only the removed key's own data goes in, so a comment changed in the guest still matches.
    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/agent/exec')
        && $request['input-data'] === "AAAAE2VjZHNhLXNoYTItbmlzdHAyNTYAAAAIbmlzdHAyNTYAAABBBCRKhcea98q0ab992AkUGe4cJRV7OHoJ+8cOl39mLXj6e5TMI7Pp9N5Pjd0dOiG3dPR6tH+zLaL4G8kKmfpDNMA=\n");
});

it('says when a removed key still works in the guest', function (): void {
    guestWithKeys(['*/agent/exec' => Http::response(['data' => null, 'message' => 'QEMU guest agent is not running'], 500)]);

    ($this->save)('')->assertOk()->assertJsonPath('data.is_removed_from_guest', false);

    Http::assertSent(fn (Request $request) => $request->method() === 'PUT'
        && ($request->data()['delete'] ?? null) === 'sshkeys');
});

it('removes nothing from the guest when keys are only added', function (): void {
    guestWithKeys([
        '*/agent/exec' => Http::response(['data' => ['pid' => 42]]),
        '*/agent/exec-status*' => Http::response(['data' => ['exited' => 1, 'exitcode' => 0]]),
    ]);

    ($this->save)(implode("\n", [LAPTOP_KEY, OLD_KEY, 'ssh-rsa AAAAB3NzaC1yc2EAAAADAQABAAABgQDuZOxXIKQkqqdNISzaRgctuD7uub7joKxZW3UF6wD422Kusmac8Tv9IijfdO2Y+NGU0E1gZZNHWciHYroPKoeo4+Qu/Z9zCh01UELBmfA5XHTNKR3netmqt+2DiZouUIcfRJcA/lVnECZWfRQ1Mfd8RvVqD/fBxQJR3evGpvS2GSy/QLz4OzZtAy/xi8odupxDM1eJktl3AFcezpyJnSYypENSaF4egJI9jxfWnU8j0wCWcuTvROksHW5L6sPVPLnjKUB53sgKIcAsNpPpuWJauW7afFtarMxD6st63PBVHzFMN4RrPYyAgPovF77h7nLC8Rf7KIBBM8XemHK/Ykh0ArLBeZ/lU7dJ6Yx5bJJ8MZT+GojSWSkLjJXnPqxqhW3IBl7xJJocXnsaJfkNio0vI6/3omADrfcAGk/RWILe+3YSQ2+a/6h8OiwAwsAY+4H+2WOGX7gOYkypaLNNLxCPRuf5JeMToI+0/DL77WVqb8/F1iMh5gLJy/eItrBs9Y8=']))
        ->assertOk()
        ->assertJsonPath('data.is_removed_from_guest', null)
        ->assertJsonPath('data.is_added_to_guest', true);

    $commands = Http::recorded(fn (Request $request) => str_ends_with($request->url(), '/agent/exec'));
    expect($commands)->toHaveCount(1)
        // Only the new one, as a whole line.
        ->and($commands->first()[0]['input-data'])->toStartWith('ssh-rsa ')->not->toContain('laptop');
});

it('goes back to the default nameservers when a server\'s own are cleared', function (): void {
    fakeProxmox();
    $this->node->update(['nameservers' => ['9.9.9.9']]);

    $this->actingAs($this->user)
        ->putJson("/api/client/v1/servers/{$this->server->uuid}/settings/network", ['nameservers' => []])
        ->assertOk();

    Http::assertSent(fn (Request $request) => $request->method() === 'PUT'
        && ($request->data()['nameserver'] ?? null) === '9.9.9.9');
});

it('takes at most the three nameservers a resolver reads', function (): void {
    $this->actingAs($this->user)
        ->putJson("/api/client/v1/servers/{$this->server->uuid}/settings/network", [
            'nameservers' => ['1.1.1.1', '1.0.0.1', '8.8.8.8', '8.8.4.4'],
        ])
        ->assertJsonValidationErrors('nameservers');
});
