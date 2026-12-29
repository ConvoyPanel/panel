<?php

use App\Services\Proxmox\Server\ProxmoxGuestAgentClient;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

// The answers below are the ones PVE 9 gave for an Ubuntu 24.04 guest.

it('returns the pid Proxmox started the command under', function () {
    fakeProxmox(['*/agent/exec' => Http::response(['data' => ['pid' => 931]])]);
    [, , $server] = createServerModel();

    $pid = app(ProxmoxGuestAgentClient::class)->setServer($server)->exec(['/usr/bin/ssh-keygen', '-lf', '/etc/ssh/ssh_host_ed25519_key.pub']);

    expect($pid)->toBe(931);
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/agent/exec')
        && $request['command'] === ['/usr/bin/ssh-keygen', '-lf', '/etc/ssh/ssh_host_ed25519_key.pub']);
});

it('reads the output of a command that has exited', function () {
    $output = "256 SHA256:1ahXHZRRfpgdwuZ+ZM/SCIhhklirHthpkTSKe/yyjzQ root@web-01 (ED25519)\n";
    fakeProxmox(['*/agent/exec-status*' => Http::response(['data' => ['exited' => 1, 'exitcode' => 0, 'out-data' => $output]])]);
    [, , $server] = createServerModel();

    $status = app(ProxmoxGuestAgentClient::class)->setServer($server)->getExecStatus(931);

    expect($status->exited)->toBeTrue()
        ->and($status->exitCode)->toBe(0)
        ->and($status->outData)->toBe($output);
    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/agent/exec-status?pid=931'));
});
