<?php

namespace App\Services\Nodes;

use App\Models\Node;
use Closure;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\TransferStats;
use Illuminate\Support\Facades\Cache;
use Psr\Http\Message\RequestInterface;
use Throwable;

/**
 * Remembers the IP address a node's name last led to, for when the name stops
 * resolving.
 *
 * A container keeps the DNS servers its host had when it started. When the
 * panel's machine boots faster than its VPN, those can't look up the VPN's
 * names, and every node entered by one is gone until the panel is restarted.
 * The address is still good, and TLS says whether it's still the same node, so
 * this is only for nodes whose certificate is checked.
 */
class NodeAddressMemory
{
    private const TTL_SECONDS = 30 * 86400;

    /** Longer than the minute between two status polls. */
    private const IN_USE_SECONDS = 150;

    /** The IP address in use because the node's name doesn't resolve, or null. */
    public function inUse(Node $node): ?string
    {
        return rescue(fn () => Cache::get($this->key($node, 'in-use')), report: false);
    }

    /**
     * Guzzle middleware for a node's client.
     *
     * @return Closure(callable): Closure
     */
    public function middleware(Node $node): Closure
    {
        return fn (callable $handler) => function (RequestInterface $request, array $options) use ($handler, $node): PromiseInterface {
            $host = trim($request->getUri()->getHost(), '[]');

            if (! $node->exists || ($options['verify'] ?? true) === false || filter_var($host, FILTER_VALIDATE_IP) !== false) {
                return $handler($request, $options);
            }

            $address = null;
            $onStats = $options['on_stats'] ?? null;
            $options['on_stats'] = function (TransferStats $stats) use (&$address, $onStats): void {
                $address = $stats->getHandlerStat('primary_ip');
                $onStats === null || $onStats($stats);
            };

            return self::send($handler, $request, $options)->then(
                function (mixed $response) use ($node, &$address) {
                    if (is_string($address) && $address !== '') {
                        $this->remember($node, $address);
                    }

                    return $response;
                },
                function (mixed $failure) use ($handler, $request, $options, $node, $host) {
                    $known = $failure instanceof Throwable && preg_match('/cURL error 6\b/', $failure->getMessage()) === 1
                        ? rescue(fn () => Cache::get($this->key($node, 'last')), report: false)
                        : null;

                    if (! is_string($known)) {
                        return Create::rejectionFor($failure);
                    }

                    $options['curl'] = [
                        CURLOPT_RESOLVE => [sprintf(
                            '%s:%d:%s',
                            $host,
                            $request->getUri()->getPort() ?? 443,
                            str_contains($known, ':') ? "[{$known}]" : $known,
                        )],
                    ] + ($options['curl'] ?? []);

                    return self::send($handler, $request, $options)->then(
                        function (mixed $response) use ($node, $known) {
                            rescue(fn () => Cache::put($this->key($node, 'in-use'), $known, self::IN_USE_SECONDS), report: false);

                            return $response;
                        },
                        // The name is what is wrong, whatever became of its old address.
                        fn () => Create::rejectionFor($failure),
                    );
                },
            );
        };
    }

    private function remember(Node $node, string $address): void
    {
        rescue(function () use ($node, $address): void {
            if (Cache::get($this->key($node, 'last')) !== $address) {
                Cache::put($this->key($node, 'last'), $address, self::TTL_SECONDS);
            }

            Cache::forget($this->key($node, 'in-use'));
        }, report: false);
    }

    /** @param  array<string, mixed>  $options */
    private static function send(callable $handler, RequestInterface $request, array $options): PromiseInterface
    {
        try {
            return $handler($request, $options);
        } catch (Throwable $exception) {
            return Create::rejectionFor($exception);
        }
    }

    private function key(Node $node, string $name): string
    {
        return "node:{$node->id}:address:".substr(md5((string) $node->anchorPublicUrl()), 0, 8).":{$name}";
    }
}
