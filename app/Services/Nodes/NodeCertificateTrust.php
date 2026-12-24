<?php

namespace App\Services\Nodes;

use App\Models\Node;
use App\Services\Proxmox\ProxmoxClient;
use Carbon\CarbonImmutable;
use Closure;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Psr\Http\Message\RequestInterface;
use Throwable;

/**
 * Which certificate a node's agent is recognized by.
 *
 * It serves either the certificate its Proxmox cluster signed, which is
 * checked against the cluster's CA alone and says nothing about names, or a
 * public one (from Proxmox's ACME support, or a reverse proxy in front of an
 * agent address), which counts only for the exact name the panel calls. The
 * admin can switch a node from one to the other in Proxmox at any time, so
 * when one check fails the call is made again with the other, and the one
 * that passed is tried first from then on.
 */
class NodeCertificateTrust
{
    /** The node's own cluster CA, without a name check. */
    public const CLUSTER = 'cluster';

    /** The public CAs, for the name that is called. */
    public const PUBLIC = 'public';

    /** Written again whenever it changes, and found out again when it's gone. */
    private const TTL_SECONDS = 86400;

    /** @return self::CLUSTER|self::PUBLIC what the node's agent passed last, or what its address suggests */
    public function of(Node $node): string
    {
        if (blank($node->tls_ca)) {
            return self::PUBLIC;
        }

        $remembered = rescue(fn () => $node->id === null ? null : Cache::get($this->key($node)), report: false);

        return in_array($remembered, [self::CLUSTER, self::PUBLIC], true)
            ? $remembered
            : ($node->agentUrlIsDerived() ? self::CLUSTER : self::PUBLIC);
    }

    /**
     * Guzzle middleware for a node's client.
     *
     * @return Closure(callable): Closure
     */
    public function middleware(Node $node): Closure
    {
        return fn (callable $handler) => function (RequestInterface $request, array $options) use ($handler, $node): PromiseInterface {
            // Verification is off for this node, or there is only one way to check it.
            if (($options['verify'] ?? true) === false || blank($node->tls_ca)) {
                return $handler($request, $options);
            }

            $first = $this->of($node);
            $second = $first === self::CLUSTER ? self::PUBLIC : self::CLUSTER;

            return $this->send($handler, $request, self::withTrust($options, $node, $first))->otherwise(
                function (mixed $failure) use ($handler, $request, $options, $node, $second) {
                    if (! $failure instanceof Throwable || ! self::isCertificateFailure($failure)) {
                        return Create::rejectionFor($failure);
                    }

                    // Nothing of the request was sent yet.
                    return $this->send($handler, $request, self::withTrust($options, $node, $second))->then(
                        function (mixed $response) use ($node, $second) {
                            if ($node->id !== null) {
                                rescue(fn () => Cache::put($this->key($node), $second, self::TTL_SECONDS), report: false);
                            }

                            return $response;
                        },
                        // Neither passed. An expired certificate is the more useful of the two reasons.
                        fn (mixed $other) => Create::rejectionFor(
                            $other instanceof Throwable && str_contains($other->getMessage(), 'has expired') ? $other : $failure,
                        ),
                    );
                },
            );
        };
    }

    /** The last day of the certificate the node's agent serves, trusted or not. Null when it can't be read. */
    public function expiry(Node $node): ?CarbonImmutable
    {
        $url = parse_url((string) $node->anchorPublicUrl());
        $context = stream_context_create(['ssl' => [
            'verify_peer' => false,
            'verify_peer_name' => false,
            'capture_peer_cert' => true,
        ]]);

        $socket = @stream_socket_client(
            sprintf('tls://%s:%d', $url['host'] ?? '', $url['port'] ?? 443),
            timeout: (float) config('convoy.guzzle.connect_timeout'),
            context: $context,
        );

        if ($socket === false) {
            return null;
        }

        $certificate = stream_context_get_params($socket)['options']['ssl']['peer_certificate'] ?? null;
        fclose($socket);

        $validTo = $certificate === null ? null : (openssl_x509_parse($certificate)['validTo_time_t'] ?? null);

        return $validTo === null ? null : CarbonImmutable::createFromTimestamp($validTo);
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    private static function withTrust(array $options, Node $node, string $trust): array
    {
        $curl = Arr::except($options['curl'] ?? [], [CURLOPT_SSL_VERIFYHOST, CURLOPT_CAPATH]);
        $tls = $trust === self::CLUSTER ? ProxmoxClient::clusterTlsOptions($node) : ['verify' => true];

        return [...$options, ...$tls, 'curl' => ($tls['curl'] ?? []) + $curl];
    }

    /** @param  array<string, mixed>  $options */
    private function send(callable $handler, RequestInterface $request, array $options): PromiseInterface
    {
        try {
            return $handler($request, $options);
        } catch (Throwable $exception) {
            return Create::rejectionFor($exception);
        }
    }

    private static function isCertificateFailure(Throwable $exception): bool
    {
        return preg_match('/cURL error 60\b/', $exception->getMessage()) === 1;
    }

    private function key(Node $node): string
    {
        return "node:{$node->id}:certificate:".substr(md5((string) $node->anchorPublicUrl()), 0, 8);
    }
}
