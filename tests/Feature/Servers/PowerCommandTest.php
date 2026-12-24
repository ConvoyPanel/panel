<?php

use App\Enums\Server\PowerCommand;
use App\Services\Proxmox\Server\ProxmoxPowerClient;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/** The parameters Proxmox VE takes for a power command. It refuses a request with any other. */
function powerParameters(string $path): array
{
    static $endpoints = null;
    $endpoints ??= collect(json_decode(file_get_contents(base_path('docs/pve-api/endpoints.json')), true))->keyBy('id');

    return array_column($endpoints["POST /nodes/{node}/qemu/{vmid}/status/{$path}"]['requestParameters'], 'name');
}

it('sends a power command with the parameters Proxmox takes for it', function (Closure $send, string $path, array $body) {
    fakeProxmox();
    [, , $server] = createServerModel();

    $send(app(ProxmoxPowerClient::class)->setServer($server));

    $request = Http::recorded(fn (Request $request) => $request->method() === 'POST')->sole()[0];

    expect($request->url())->toEndWith("/qemu/{$server->vmid}/status/{$path}")
        ->and($request->data())->toBe($body)
        // Without any, the body is a JSON list, which Proxmox can't read.
        ->and($request->body())->toStartWith('{')
        ->and(array_diff(array_keys($body), powerParameters($path)))->toBe([]);
})->with([
    'start' => [fn (ProxmoxPowerClient $client) => $client->send(PowerCommand::START), 'start', ['timeout' => 30]],
    'restart' => [fn (ProxmoxPowerClient $client) => $client->send(PowerCommand::RESTART), 'reboot', ['timeout' => 300]],
    'shutdown' => [fn (ProxmoxPowerClient $client) => $client->send(PowerCommand::SHUTDOWN), 'shutdown', ['timeout' => 300]],
    'kill' => [fn (ProxmoxPowerClient $client) => $client->send(PowerCommand::KILL), 'stop', ['timeout' => 30]],
    'reset' => [fn (ProxmoxPowerClient $client) => $client->send(PowerCommand::RESET), 'reset', ['skiplock' => false]],
    'suspend' => [fn (ProxmoxPowerClient $client) => $client->send(PowerCommand::SUSPEND), 'suspend', ['skiplock' => false]],
    'resume' => [fn (ProxmoxPowerClient $client) => $client->send(PowerCommand::RESUME), 'resume', ['skiplock' => false]],
    'a shutdown that ends in a stop' => [fn (ProxmoxPowerClient $client) => $client->shutDownOrKill(120), 'shutdown', ['timeout' => 120, 'forceStop' => true]],
]);
