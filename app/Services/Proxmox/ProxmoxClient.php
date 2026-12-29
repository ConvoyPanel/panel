<?php

namespace App\Services\Proxmox;

use App\Enums\Server\UncheckedGuest;
use App\Exceptions\Proxmox\AgentUnavailableException;
use App\Exceptions\Proxmox\RequestException;
use App\Models\Node;
use App\Models\Server;
use App\Services\Api\JWTService;
use App\Services\Nodes\NodeCertificateTrust;
use App\Services\Servers\GuestIdentityGuard;
use App\Support\Anchor\AnchorProtocol;
use Carbon\CarbonImmutable;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Webmozart\Assert\Assert;

abstract class ProxmoxClient
{
    protected ?Server $server = null;

    protected Node $node;

    private ?UncheckedGuest $unchecked = null;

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

    /**
     * This client without the check that the VM is the server's, for a request that is meant for
     * another VM. The original keeps checking.
     */
    public function unchecked(UncheckedGuest $reason): static
    {
        $client = clone $this;
        $client->unchecked = $reason;

        return $client;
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
     * Guzzle's TLS options for a node's agent at the node's own address.
     *
     * The agent serves the node's Proxmox certificate, or a public one. Which
     * of the two it is can change, so {@see NodeCertificateTrust} picks again
     * when the check fails.
     *
     * @return array<string, mixed>
     */
    public static function tlsOptions(Node $node): array
    {
        return $node->should_verify_tls && filled($node->tls_ca)
            ? self::clusterTlsOptions($node)
            : ['verify' => (bool) $node->should_verify_tls];
    }

    /**
     * Trusts the node's cluster CA and nothing else, and doesn't check the name.
     *
     * Proxmox issues each node a certificate for the names and addresses it had
     * at install time, so the address the panel actually uses -- a tailnet IP,
     * a VPN name, a NAT'd public address -- is usually not in it. The CA is
     * what identifies the node: it signs only the members of that one cluster,
     * and every member already holds its key.
     *
     * cURL also trusts the CAs in its default directory, whatever file it is
     * given. Without the name check that would be every public certificate
     * there is, so the directory is replaced with an empty one.
     *
     * @return array{verify: string, curl: array<int, mixed>}
     */
    public static function clusterTlsOptions(Node $node): array
    {
        $directory = storage_path('app/proxmox-ca');
        $path = $directory.'/'.hash('sha256', (string) $node->tls_ca).'.pem';

        // Guzzle takes a CA as a file, so it is written once per distinct certificate.
        File::ensureDirectoryExists("{$directory}/none");

        if (! is_file($path)) {
            File::put($path, (string) $node->tls_ca);
        }

        return [
            'verify' => $path,
            'curl' => [
                CURLOPT_SSL_VERIFYHOST => 0,
                CURLOPT_CAPATH => "{$directory}/none",
            ],
        ];
    }

    /**
     * A pre-configured HTTP client for this node's Proxmox API.
     *
     * The panel never calls Proxmox itself. Each request goes to the node's
     * agent, which forwards it to the node's own API with a token that never
     * leaves the host. The agent takes a request only with a token minted for
     * exactly that request, its method, path, query and body, so each one is
     * signed as it is sent, once its final URL is known.
     *
     * A request that concerns a VM is only sent when the VM is the server's,
     * see {@see GuestIdentityGuard}.
     *
     * Operations performed with the returned client throw a RequestException
     * on HTTP failures, whether Proxmox or the agent refused.
     *
     * @throws AgentUnavailableException when the node has no agent that can carry the call
     */
    public function getHttpClient(): PendingRequest
    {
        $node = $this->getNode();

        if (! $node->proxiesProxmox()) {
            throw AgentUnavailableException::for($node);
        }

        return $node->anchorHttp()
            ->timeout(config('convoy.guzzle.timeout'))
            ->baseUrl(rtrim((string) $node->anchorPublicUrl(), '/').AnchorProtocol::PVE_PROXY_PATH)
            ->withHeaders([
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
            ])
            ->withMiddleware(app(GuestIdentityGuard::class)->middleware($node, $this->server, $this->unchecked))
            ->withRequestMiddleware(fn (RequestInterface $request): RequestInterface => self::withObjectBody($request))
            ->withRequestMiddleware(fn (RequestInterface $request) => $request->withHeader(
                'Authorization',
                'Bearer '.self::tokenFor($node, $request),
            ))
            ->withResponseMiddleware(fn (ResponseInterface $response): ResponseInterface => self::withProxmoxReason($response))
            ->throw(function (Response $response) {
                throw new RequestException($response);
            });
    }

    /**
     * A POST or PUT with no parameters goes out as `{}`, not `[]`.
     *
     * Laravel encodes empty data as a JSON array, and Proxmox reads a JSON
     * body as its parameters, so `[]` fails with "Not a HASH reference".
     * Applying SDN changes, rolling back a snapshot and the guest agent's
     * ping, shutdown and fstrim all take no parameters. Runs before the
     * request is signed, so the token covers the body that is sent.
     */
    private static function withObjectBody(RequestInterface $request): RequestInterface
    {
        $body = $request->getBody();
        $contents = (string) $body;
        if ($body->isSeekable()) {
            $body->rewind();
        }

        return $contents === '[]'
            ? $request->withBody(Utils::streamFor('{}'))
            : $request;
    }

    /**
     * The agent's token for one request: its method, the Proxmox path and
     * query exactly as they go on the wire, and the SHA-256 of its body.
     */
    private static function tokenFor(Node $node, RequestInterface $request): string
    {
        $uri = $request->getUri();
        $path = Str::after($uri->getPath(), AnchorProtocol::PVE_PROXY_PATH);
        if ($uri->getQuery() !== '') {
            $path .= '?'.$uri->getQuery();
        }

        $body = $request->getBody();
        $contents = (string) $body;
        if ($body->isSeekable()) {
            $body->rewind();
        }

        return app(JWTService::class)->issue(
            signingKey: (string) $node->anchorSecret(),
            audience: (string) $node->anchorUuid(),
            identifier: $node->anchorUuid().Str::random(),
            claims: [
                'protocol' => AnchorProtocol::VERSION,
                'pve' => [
                    'method' => strtoupper($request->getMethod()),
                    'path' => $path,
                    'sha256' => hash('sha256', $contents),
                ],
            ],
            expiresAt: CarbonImmutable::now()->addMinutes(2),
            subject: (string) $node->anchorUuid(),
        )->toString();
    }

    /**
     * Put Proxmox's reason phrase back on the response.
     *
     * Proxmox puts its error messages there ("VM 101 not running"), and the
     * agent passes it on in a header as well, because a reverse proxy in front
     * of the agent rewrites the status line. A failure without that header is
     * the agent's own, and its message is what goes in the reason instead.
     */
    private static function withProxmoxReason(ResponseInterface $response): ResponseInterface
    {
        $reason = $response->getHeaderLine(AnchorProtocol::PVE_REASON_HEADER);

        if ($reason !== '') {
            return $response->withStatus($response->getStatusCode(), $reason);
        }

        if ($response->getStatusCode() < 400) {
            return $response;
        }

        $error = json_decode((string) $response->getBody(), true)['error'] ?? null;

        if (! is_string($error) || $error === '') {
            return $response;
        }

        return $response->withStatus($response->getStatusCode(), RequestException::AGENT_PREFIX.$error);
    }

    /**
     * @throws AgentUnavailableException
     */
    public function getHttpClientWithParams(array $params = []): PendingRequest
    {
        if (filled($this->node)) {
            $params['node'] = $this->node->name;
        }

        if (filled($this->server)) {
            $params['server'] = $this->server->vmid;
        }

        return $this->getHttpClient()
            ->withUrlParameters($params);
    }
}
