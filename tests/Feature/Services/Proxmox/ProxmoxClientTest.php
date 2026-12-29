<?php

use App\Data\Node\Status\NodeStatusData;
use App\Enums\Node\ConnectionErrorCode;
use App\Exceptions\Proxmox\AgentUnavailableException;
use App\Exceptions\Proxmox\RequestException;
use App\Models\Node;
use App\Services\Api\JWTService;
use App\Services\Proxmox\Node\ProxmoxStatusClient;
use App\Support\Anchor\AnchorProtocol;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

function proxiedNode(array $attributes = []): Node
{
    return Node::factory()->create([
        'name' => 'pve-01',
        'fqdn' => 'pve-01.example.com',
        'agent_public_url' => null,
        ...$attributes,
    ]);
}

function proxmoxClientFor(Node $node): ProxmoxStatusClient
{
    return app(ProxmoxStatusClient::class)->setNode($node);
}

/** @return array<string, mixed> the `pve` claim of the token a request carried */
function pveClaim(Node $node, Request $request): array
{
    $token = substr($request->header('Authorization')[0], strlen('Bearer '));
    $parsed = app(JWTService::class)->decode($node->anchorSecret(), $token);

    expect($parsed->claims()->get('aud'))->toBe([$node->anchorUuid()])
        ->and($parsed->claims()->get('protocol'))->toBe(AnchorProtocol::VERSION);

    return $parsed->claims()->get('pve');
}

it('sends Proxmox calls to the node agent, signed for exactly that request', function () {
    Http::fake(['*' => Http::response(['data' => null])]);
    $node = proxiedNode();

    proxmoxClientFor($node)->getHttpClientWithParams()
        ->post('/api2/json/nodes/{node}/storage/local/content', ['size' => 2048]);

    Http::assertSent(function (Request $request) use ($node) {
        expect($request->url())->toBe('https://pve-01.example.com:2115/api/v1/pve/api2/json/nodes/pve-01/storage/local/content')
            ->and(pveClaim($node, $request))->toBe([
                'method' => 'POST',
                'path' => '/api2/json/nodes/pve-01/storage/local/content',
                'sha256' => hash('sha256', '{"size":2048}'),
            ])
            // The body still goes out after it was hashed.
            ->and($request->body())->toBe('{"size":2048}');

        return true;
    });
});

/**
 * Laravel encodes no data as `[]`, which Proxmox can't read as parameters
 * ("Not a HASH reference"). Applying SDN changes sends nothing else.
 */
it('sends a call with no parameters as an empty JSON object', function () {
    Http::fake(['*' => Http::response(['data' => 'UPID:pve-01:1'])]);
    $node = proxiedNode();

    proxmoxClientFor($node)->getHttpClient()->put('/api2/json/cluster/sdn');

    Http::assertSent(function (Request $request) use ($node) {
        expect($request->body())->toBe('{}')
            ->and(pveClaim($node, $request)['sha256'])->toBe(hash('sha256', '{}'));

        return true;
    });
});

it('signs the query along with the path', function () {
    Http::fake(['*' => Http::response(['data' => []])]);
    $node = proxiedNode();

    proxmoxClientFor($node)->getHttpClientWithParams()
        ->get('/api2/json/nodes/{node}/tasks', ['limit' => 5, 'vmid' => 101]);

    Http::assertSent(fn (Request $request): bool => pveClaim($node, $request) === [
        'method' => 'GET',
        'path' => '/api2/json/nodes/pve-01/tasks?limit=5&vmid=101',
        'sha256' => hash('sha256', ''),
    ]);
});

it('keeps Proxmox error messages that the agent passes on', function () {
    Http::fake(['*' => Http::response(['data' => null], 500, [AnchorProtocol::PVE_REASON_HEADER => 'VM 101 not running'])]);

    expect(fn (): NodeStatusData => proxmoxClientFor(proxiedNode())->getStatus())
        ->toThrow(RequestException::class, 'VM 101 not running');
});

it('says when the agent refused the call itself', function () {
    Http::fake(['*' => Http::response([
        'error' => 'this Anchor has no Proxmox API token. Run the enrollment command from the panel again',
    ], 409)]);

    try {
        proxmoxClientFor(proxiedNode())->getStatus();
        $this->fail('Expected the call to fail.');
    } catch (RequestException $exception) {
        expect($exception->getMessage())
            ->toBe('Anchor: this Anchor has no Proxmox API token. Run the enrollment command from the panel again')
            ->and(ConnectionErrorCode::classify($exception->getMessage()))->toBe(ConnectionErrorCode::AGENT_UNAVAILABLE);
    }
});

it('names the agent when it cannot reach Proxmox on the node', function () {
    Http::fake(['*' => Http::response([
        'error' => 'Anchor could not reach the Proxmox API on this node: connection refused',
    ], 502)]);

    try {
        proxmoxClientFor(proxiedNode())->getStatus();
        $this->fail('Expected the call to fail.');
    } catch (RequestException $exception) {
        expect(ConnectionErrorCode::classify($exception->getMessage()))->toBe(ConnectionErrorCode::PROXMOX_UNREACHABLE);
    }
});

it('does not call a node without an agent that carries Proxmox calls', function (Closure $node, string $message) {
    Http::fake();

    expect(fn (): NodeStatusData => proxmoxClientFor($node())->getStatus())
        ->toThrow(AgentUnavailableException::class, $message);

    Http::assertNothingSent();
})->with([
    'no agent' => [
        fn () => Node::factory()->withoutAgent()->create(['name' => 'pve-01']),
        "Anchor isn't installed on pve-01.",
    ],
    'an older agent' => [
        fn (): Node => proxiedNode(['agent_capabilities' => ['console.qemu.vnc']]),
        "Anchor on pve-01 can't carry Proxmox API calls.",
    ],
]);

it('files a node it cannot reach through Anchor under the agent', function (Closure $node) {
    expect(ConnectionErrorCode::classify(AgentUnavailableException::for($node())->getMessage()))
        ->toBe(ConnectionErrorCode::AGENT_UNAVAILABLE);
})->with([
    'no agent' => [fn () => Node::factory()->withoutAgent()->create()],
    'an older agent' => [fn (): Node => proxiedNode(['agent_capabilities' => ['console.qemu.vnc']])],
]);
