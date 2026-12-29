<?php

use Illuminate\Support\Facades\Http;

it('reports storage usage from the guest agent', function (): void {
    fakeProxmox(['*/agent/get-fsinfo' => Http::response(['data' => ['result' => [
        ['name' => 'sda1', 'mountpoint' => '/', 'type' => 'ext4', 'used-bytes' => 1024, 'total-bytes' => 4096, 'disk' => []],
    ]]])]);
    [$user, $_, $server] = createServerModel();

    $this->actingAs($user)->getJson("/api/client/v1/servers/{$server->uuid}/resources")
        ->assertOk()
        ->assertJsonPath('data.used_bytes', 1024)
        ->assertJsonPath('data.total_bytes', 4096);
});

it('says the guest agent is unavailable when it is off in the config', function (): void {
    // An imported guest may not have `agent: 1`. Proxmox answers 500 for that, which used to
    // reach the browser as a 500 instead of the 409 the overview falls back on.
    fakeProxmox(['*/agent/get-fsinfo' => Http::response(['data' => null, 'message' => "No QEMU guest agent configured\n"], 500)]);
    [$user, $_, $server] = createServerModel();

    $this->actingAs($user)->getJson("/api/client/v1/servers/{$server->uuid}/resources")
        ->assertConflict()
        ->assertJsonPath('code', 'guest_agent_unavailable');
});
