<?php

namespace App\Services\Servers;

use App\Enums\Server\UncheckedGuest;
use App\Exceptions\Http\Server\GuestIdentityException;
use App\Models\Node;
use App\Models\Server;
use App\Services\Proxmox\GuestRequest;
use App\Services\Proxmox\ProxmoxClient;
use Closure;
use GuzzleHttp\Promise\PromiseInterface;
use LogicException;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Keeps the panel's requests away from a VM that isn't the server's.
 *
 * Every request of every {@see ProxmoxClient} goes through this. One that changes a VM, or reads
 * what is in it, is sent once the VM has been compared with the server (see
 * {@see GuestIdentityService::assertNotReplaced()}), which costs one read of its config per server
 * and action. A node that doesn't answer fails that read the way it would have failed the request.
 *
 * A request about a VM that isn't at the server's own node and VMID can't be compared, so it has
 * to say why it's sent: {@see ProxmoxClient::unchecked()}.
 */
class GuestIdentityGuard
{
    public function __construct(
        private GuestIdentityService $identity,
        private RecognizedGuests $recognized,
    ) {}

    /** Guzzle middleware for the requests a client sends to $node for $server. */
    public function middleware(Node $node, ?Server $server, ?UncheckedGuest $unchecked): callable
    {
        return fn (callable $handler): Closure => function (RequestInterface $request, array $options) use ($handler, $node, $server, $unchecked): PromiseInterface {
            $guest = $unchecked === null ? GuestRequest::from($request) : null;

            if ($guest === null) {
                return $handler($request, $options);
            }

            $own = $this->isOwn($guest, $node, $server) ? $server : null;

            if ($guest->needsCheck()) {
                $this->check($guest, $own);
            }

            $response = $handler($request, $options);

            return $own !== null && $guest->readsConfig()
                ? $response->then(fn (ResponseInterface $response): ResponseInterface => $this->compare($own, $response))
                : $response;
        };
    }

    /**
     * The same check for what reaches a VM through Anchor, where the request doesn't name the VM
     * the way Proxmox does.
     *
     * @throws GuestIdentityException
     */
    public function ensureOwn(Server $server, bool $isWrite = true): void
    {
        if (! $this->recognized->has($server, $isWrite)) {
            $this->identity->assertNotReplaced($server);
        }
    }

    /** @throws GuestIdentityException */
    private function check(GuestRequest $guest, ?Server $own): void
    {
        if ($own !== null) {
            $this->ensureOwn($own, $guest->isWrite);

            return;
        }

        if ($guest->isWrite) {
            throw new LogicException(sprintf(
                "A request that changes VMID %s on %s isn't for the VM of the client's server. Say why it is sent with unchecked().",
                $guest->vmid ?? '(none)',
                $guest->node ?? 'the cluster',
            ));
        }
    }

    /** Whether the request is for the VMID and the node that the panel has for the server. */
    private function isOwn(GuestRequest $guest, Node $node, ?Server $server): bool
    {
        return $server !== null
            && $server->exists
            && $guest->vmid === (int) $server->vmid
            && $node->is($server->node)
            && ($guest->node === null || $guest->node === $node->name);
    }

    /**
     * What a config says about whose VM it is, at no extra request.
     *
     * @throws GuestIdentityException
     */
    private function compare(Server $server, ResponseInterface $response): ResponseInterface
    {
        $body = $response->getBody();
        $config = json_decode((string) $body, true)['data'] ?? null;

        if ($body->isSeekable()) {
            $body->rewind();
        }

        if ($response->getStatusCode() >= 300 || ! is_array($config) || $config === []) {
            return $response;
        }

        if ($this->recognized->has($server, isWrite: true)) {
            return $response;
        }

        // `/pending` answers with a row for each setting.
        $this->identity->assertConfigNotReplaced($server, array_is_list($config)
            ? array_column($config, 'value', 'key')
            : $config);

        return $response;
    }
}
