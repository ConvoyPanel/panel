<?php

use App\Models\Node;
use App\Models\User;
use App\Services\Nodes\NodeAddressMemory;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\TransferStats;
use Illuminate\Support\Facades\Cache;

beforeEach(function (): void {
    Cache::flush();

    $this->node = Node::factory()->create(['fqdn' => 'pve-01.tailnet.ts.net', 'should_verify_tls' => true]);
    $this->resolves = true;

    // cURL, as far as names go: without DNS only an address it's given gets through.
    $this->call = function (array $options = []) {
        $handler = function (Request $request, array $options) {
            $given = $options['curl'][CURLOPT_RESOLVE][0] ?? null;

            if (! $this->resolves && $given === null) {
                return Create::rejectionFor(new ConnectException(
                    'cURL error 6: Could not resolve host: pve-01.tailnet.ts.net',
                    $request,
                ));
            }

            ($options['on_stats'] ?? fn () => null)(new TransferStats($request, null, 0.1, null, ['primary_ip' => '100.64.0.7']));

            return Create::promiseFor(new Response(200, [], (string) $given));
        };

        return (app(NodeAddressMemory::class)->middleware($this->node)($handler))(
            new Request('GET', $options['url'] ?? 'https://pve-01.tailnet.ts.net:2115/api/v1/info'),
            $options,
        )->wait();
    };
});

it('uses the last address that worked while the name does not resolve', function (): void {
    ($this->call)();
    $this->resolves = false;

    expect((string) ($this->call)()->getBody())->toBe('pve-01.tailnet.ts.net:2115:100.64.0.7')
        ->and(app(NodeAddressMemory::class)->inUse($this->node))->toBe('100.64.0.7');

    $this->actingAs(User::factory()->create(['is_root_admin' => true]))
        ->getJson("/api/admin/nodes/{$this->node->id}")
        ->assertJsonPath('data.address_in_use', '100.64.0.7');

    $this->resolves = true;
    ($this->call)();
    expect(app(NodeAddressMemory::class)->inUse($this->node))->toBeNull();
});

it('fails on the name when it never knew an address', function (): void {
    $this->resolves = false;

    expect($this->call)->toThrow(ConnectException::class, 'Could not resolve host');
});

it('does not send a node\'s calls to an old address when nothing checks who answers', function (): void {
    ($this->call)(['verify' => false]);
    $this->resolves = false;

    expect(fn () => ($this->call)(['verify' => false]))->toThrow(ConnectException::class);
});
