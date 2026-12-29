<?php

namespace App\Services\Nodes;

use App\Enums\Node\ConnectionErrorCode;
use App\Enums\Node\NodeStatus;
use App\Exceptions\Proxmox\NodeDownException;
use App\Jobs\Middleware\SkipIfNodeIsDown;
use App\Jobs\Node\PollNodeStatusJob;
use App\Models\Node;
use App\Support\Anchor\AnchorProtocol;
use Closure;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Throwable;
use WeakMap;

/**
 * Remembers which nodes aren't answering, so requests stop waiting for them.
 *
 * A call to a node that is off waits for the whole connect timeout, and a few
 * of those at once hold every web thread. Every call the panel makes to a node
 * goes through {@see Node::anchorHttp()}, which reports here how it went. After
 * two failed connections in a row the node is down, and web requests fail at
 * once with a {@see NodeDownException}. One call in every {@see RETRY_SECONDS}
 * is still made, and any answer from the node ends it.
 *
 * Only a connection that couldn't be made counts. A call that was accepted and
 * took too long says the node is slow, not that it's gone.
 *
 * Queued jobs aren't stopped: a build or a power action has its own retries.
 * Scheduled work that can wait for the next run skips the node with
 * {@see SkipIfNodeIsDown}.
 *
 * The state is in the cache, which every web and queue process shares. It
 * expires on its own, and a cache that can't be read means no node is down.
 */
class NodeReachability
{
    public const FAILED_CONNECTIONS = 2;

    /** How often one call is let through to a node that is down. */
    public const RETRY_SECONDS = 15;

    /** Longer than the minute between two status polls, which keep it up to date. */
    private const TTL_SECONDS = 150;

    private bool $failsFast = false;

    private int $probes = 0;

    /** @var WeakMap<Throwable, true> the failed connections it knows of, see {@see isKnown()} */
    private WeakMap $failures;

    public function __construct()
    {
        $this->failures = new WeakMap;
    }

    public function isDown(Node $node): bool
    {
        return $this->state($node) !== null;
    }

    /** From here on, calls to a node that is down fail at once. Called for web requests. */
    public function failFast(bool $failsFast = true): void
    {
        $this->failsFast = $failsFast;
    }

    /**
     * Make the calls in here even to a node that is down, for the checks that
     * find out whether it's back. How they went is still recorded.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function probe(Closure $callback): mixed
    {
        $this->probes++;

        try {
            return $callback();
        } finally {
            $this->probes--;
        }
    }

    /**
     * Mark a node down whose connection works but whose Proxmox doesn't answer.
     * Only the status poll can tell, so only {@see markUp()} ends it early.
     */
    public function markDown(Node $node, ConnectionErrorCode $error, string $reason): void
    {
        $this->putDown($node, $error, $reason, held: true);
    }

    public function markUp(Node $node): void
    {
        $this->cache(function () use ($node): void {
            Cache::forget($this->key($node, 'failures'));
            Cache::forget($this->key($node, 'down'));
        });
    }

    /**
     * Guzzle middleware for a node's client: refuses the call when the node is
     * down, and records whether it connected otherwise.
     *
     * @return Closure(callable): Closure
     */
    public function middleware(Node $node): Closure
    {
        return fn (callable $handler) => function (RequestInterface $request, array $options) use ($handler, $node): PromiseInterface {
            $refusal = $this->refusal($node, $request);

            if ($refusal !== null) {
                return Create::rejectionFor($refusal);
            }

            try {
                $promise = $handler($request, $options);
            } catch (Throwable $exception) {
                $promise = Create::rejectionFor($exception);
            }

            return $promise->then(
                function (ResponseInterface $response) use ($node, $request) {
                    $this->recordSuccess($node);
                    $this->recheckAfter($node, $request, $response);

                    return $response;
                },
                function (mixed $reason) use ($node) {
                    if ($reason instanceof Throwable && self::isFailedConnection($reason)) {
                        $this->failures[$reason] = true;
                        $this->recordFailure($node, $reason);
                    }

                    return Create::rejectionFor($reason);
                },
            );
        };
    }

    /**
     * Whether a call failed before the node took it: the name didn't resolve,
     * the connection was refused, or it wasn't up within the connect timeout.
     */
    public static function isFailedConnection(Throwable $exception): bool
    {
        for ($cause = $exception; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof ConnectException) {
                $context = $cause->getHandlerContext();
                break;
            }
        }

        $message = $exception->getMessage();
        $error = $context['errno'] ?? (preg_match('/cURL error (\d+)/', $message, $matches) === 1 ? (int) $matches[1] : null);

        return match ($error) {
            CURLE_COULDNT_RESOLVE_HOST, CURLE_COULDNT_CONNECT, CURLE_SSL_CONNECT_ERROR => true,
            // cURL has one code for both kinds of timeout. The time to the
            // start of the transfer stays 0 when the connection never came up.
            CURLE_OPERATION_TIMEDOUT => isset($context['pretransfer_time'])
                ? (float) $context['pretransfer_time'] === 0.0
                : ! str_contains($message, 'Operation timed out'),
            default => false,
        };
    }

    /**
     * Whether an exception says that a node couldn't be connected to. That is
     * logged once, here or by the status poll, so a request or a job that ran
     * into it, and each of the job's retries, needs no error of its own.
     */
    public function isKnown(Throwable $exception): bool
    {
        for ($cause = $exception; $cause !== null; $cause = $cause->getPrevious()) {
            if (isset($this->failures[$cause])) {
                return true;
            }
        }

        return false;
    }

    private function recordFailure(Node $node, Throwable $exception): void
    {
        $failures = $this->cache(function () use ($node) {
            $key = $this->key($node, 'failures');

            Cache::add($key, 0, self::TTL_SECONDS);

            return (int) Cache::increment($key);
        }) ?? 0;

        // Once for an outage. The poll says it itself.
        if ($failures === 1 && $this->probes === 0 && ! $this->isDown($node)) {
            Log::warning("Couldn't connect to node {$node->name}: {$exception->getMessage()}");
        }

        if ($failures >= self::FAILED_CONNECTIONS || $this->isDown($node)) {
            $this->putDown(
                $node,
                ConnectionErrorCode::fromException($exception),
                $exception->getMessage(),
                held: $this->state($node)['held'] ?? false,
            );
        }
    }

    private function recordSuccess(Node $node): void
    {
        $state = $this->state($node);

        if ($state['held'] ?? false) {
            return;
        }

        $this->cache(fn () => Cache::forget($this->key($node, 'failures')));

        if ($state === null) {
            return;
        }

        $this->markUp($node);

        // So the panel shows it now, not at the next poll. A poll that finds
        // the node back is already doing that.
        if ($this->probes === 0) {
            PollNodeStatusJob::dispatch($node->id);
        }
    }

    /**
     * Polls the node now instead of within the minute, when Proxmox's answer
     * to a call says that what the last poll recorded has changed: it refused
     * the token Anchor uses, or it answers again after it had stopped to.
     */
    private function recheckAfter(Node $node, RequestInterface $request, ResponseInterface $response): void
    {
        if ($this->probes > 0 || ! $node->exists || ! str_contains($request->getUri()->getPath(), AnchorProtocol::PVE_PROXY_PATH)) {
            return;
        }

        $isFromProxmox = $response->getStatusCode() < 400 || $response->hasHeader(AnchorProtocol::PVE_REASON_HEADER);
        $isChanged = $response->getStatusCode() === 401
            ? $isFromProxmox && $node->currentStatus() !== NodeStatus::UNREACHABLE
            : $isFromProxmox && $response->getStatusCode() < 500 && ($this->state($node)['held'] ?? false);

        if ($isChanged && $this->cache(fn () => Cache::add($this->key($node, 'recheck'), true, self::RETRY_SECONDS))) {
            PollNodeStatusJob::dispatch($node->id);
        }
    }

    private function refusal(Node $node, RequestInterface $request): ?NodeDownException
    {
        if (! $this->failsFast || $this->probes > 0) {
            return null;
        }

        $state = $this->state($node);

        if ($state === null) {
            return null;
        }

        // Anchor still answers for itself when it's Proxmox that doesn't.
        if ($state['held'] && ! str_contains($request->getUri()->getPath(), AnchorProtocol::PVE_PROXY_PATH)) {
            return null;
        }

        // The first caller in each interval finds out whether the node is back.
        $retries = $this->cache(fn () => Cache::add($this->key($node, 'retry'), true, self::RETRY_SECONDS)) ?? true;

        return $retries ? null : new NodeDownException($node, $state['error'], $state['reason']);
    }

    private function putDown(Node $node, ConnectionErrorCode $error, string $reason, bool $held = false): void
    {
        if (! $node->exists) {
            return;
        }

        $this->cache(function () use ($node, $error, $reason, $held): void {
            // Right after a failed call there's no point in letting another one through.
            Cache::put($this->key($node, 'retry'), true, self::RETRY_SECONDS);
            Cache::put($this->key($node, 'down'), [
                'error' => $error->value,
                'reason' => $reason,
                'held' => $held,
            ], self::TTL_SECONDS);
        });
    }

    /** @return array{error: ConnectionErrorCode, reason: string, held: bool}|null */
    private function state(Node $node): ?array
    {
        if (! $node->exists) {
            return null;
        }

        $state = $this->cache(fn () => Cache::get($this->key($node, 'down')));

        return is_array($state)
            ? [...$state, 'error' => ConnectionErrorCode::tryFrom($state['error']) ?? ConnectionErrorCode::OTHER]
            : null;
    }

    /** The address is part of the key, so a node that gets another one starts over. */
    private function key(Node $node, string $name): string
    {
        return "node:{$node->id}:reachability:".substr(md5((string) $node->anchorPublicUrl()), 0, 8).":{$name}";
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T|null null when the cache is out
     */
    private function cache(Closure $callback): mixed
    {
        try {
            return $callback();
        } catch (Throwable) {
            return null;
        }
    }
}
