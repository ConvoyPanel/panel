<?php

namespace App\Services\Proxmox;

use App\Exceptions\Proxmox\RequestException;
use App\Models\Node;
use App\Models\Server;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Webmozart\Assert\Assert;

abstract class ProxmoxClient
{
    protected ?Server $server = null;

    protected Node $node;

    public function setServer(Server $server): static
    {
        $this->server = $server;
        $this->node = $server->node;

        return $this;
    }

    public function setNode(Node $node): static
    {
        $this->node = $node;

        return $this;
    }

    protected function getServer(): Server
    {
        Assert::isInstanceOf(
            $this->server,
            Server::class,
            'Server is not set or invalid.'
        );

        return $this->server;
    }

    protected function getNode(): Node
    {
        if (! isset($this->node)) {
            throw new \LogicException('Node is not set.');
        }

        return $this->node;
    }

    public function getData(array|string $response): mixed
    {
        return $response['data'] ?? $response;
    }

    /**
     * Guzzle's `verify` option for a node.
     *
     * A node enrolled through Anchor may carry its cluster's CA (`tls_ca`),
     * which is what signs Proxmox's own certificate. Guzzle takes a CA bundle
     * as a file, so it is written once per distinct certificate.
     */
    public static function tlsVerification(Node $node): bool|string
    {
        if (! $node->should_verify_tls || blank($node->tls_ca)) {
            return (bool) $node->should_verify_tls;
        }

        $path = storage_path('app/proxmox-ca/'.hash('sha256', $node->tls_ca).'.pem');

        if (! is_file($path)) {
            File::ensureDirectoryExists(dirname($path));
            File::put($path, $node->tls_ca);
        }

        return $path;
    }

    /**
     * Guzzle's TLS options for anything served with a node's Proxmox certificate.
     *
     * When the node carries its cluster CA, the chain is checked against that CA
     * alone and the hostname is not. Proxmox issues each node a certificate for
     * the names and addresses it had at install time, so the address the panel
     * actually uses -- a tailnet IP, a VPN name, a NAT'd public address -- is
     * usually not in it. The CA is what identifies the node: it signs only the
     * members of that one cluster, and every member already holds its key.
     *
     * A node verified through the system trust store (a public certificate)
     * keeps the full hostname check, because there the CA vouches for names, not
     * for a cluster.
     *
     * @return array<string, mixed>
     */
    public static function tlsOptions(Node $node): array
    {
        $verify = self::tlsVerification($node);

        if (! is_string($verify)) {
            return ['verify' => $verify];
        }

        return ['verify' => $verify, 'curl' => [CURLOPT_SSL_VERIFYHOST => 0]];
    }

    /**
     * Get a pre-configured HTTP client for Proxmox API requests.
     *
     * Note: Operations performed with the returned client are configured to throw
     * a RequestException on HTTP request failures.
     *
     * @noinspection PhpDocRedundantThrowsInspection PhpStorm might flag this as redundant because the method itself doesn't throw.
     *
     * @throws RequestException
     */
    public function getHttpClient(
        bool $shouldAuthorize = true,
    ): PendingRequest {
        $client = Http::withOptions([
            ...self::tlsOptions($this->getNode()),
            'timeout' => config('convoy.guzzle.timeout'),
            'connect_timeout' => config('convoy.guzzle.connect_timeout'),
        ])
            ->baseUrl("https://{$this->node->urlHost()}:{$this->node->port}/")
            ->withHeaders([
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
            ]);

        if ($shouldAuthorize) {
            $client->withHeaders([
                'Authorization' => "PVEAPIToken={$this->node->token_id}={$this->node->token_secret}",
            ]);
        }

        return $client->throw(function (Response $response) {
            throw new RequestException($response);
        });
    }

    /**
     * @throws RequestException
     */
    public function getHttpClientWithParams(
        array $params = [],
        bool $shouldAuthorize = true,
    ): PendingRequest {
        if (filled($this->node)) {
            $params['node'] = $this->node->name;
        }

        if (filled($this->server)) {
            $params['server'] = $this->server->vmid;
        }

        return $this->getHttpClient($shouldAuthorize)
            ->withUrlParameters($params);
    }
}
