<?php

namespace App\Services\ISOs;

use App\Models\ISO;
use App\Models\Node;
use App\Models\Server;
use Illuminate\Support\Facades\Cache;

/**
 * The mounts that wait for the server's node to download the ISO.
 *
 * Kept in the cache: one that is lost costs a second press on Mount.
 */
class PendingMounts
{
    /** A large ISO over a slow link. */
    public const HOURS = 6;

    private const FAILED_MINUTES = 30;

    /** @param  bool  $restarts  whether the server restarts from the ISO once it's there */
    public function wait(Server $server, ISO $iso, bool $restarts = false): void
    {
        Cache::put($this->key($server, $iso), ['error' => null, 'restarts' => $restarts], now()->addHours(self::HOURS));
    }

    public function isWaiting(Server $server, ISO $iso): bool
    {
        $mount = $this->find($server, $iso);

        return $mount !== null && $mount['error'] === null;
    }

    /** @param  ?string  $customerError  what a customer reads, where the error isn't about the node or the link */
    public function fail(Server $server, ISO $iso, string $error, ?string $customerError = null): void
    {
        Cache::put($this->key($server, $iso), ['error' => $error, 'customer_error' => $customerError], now()->addMinutes(self::FAILED_MINUTES));
    }

    public function forget(Server $server, ISO $iso): void
    {
        Cache::forget($this->key($server, $iso));
    }

    /** @return ?array{error: ?string, customer_error?: ?string, restarts?: bool} null when nothing waits, `error` when it won't come any more */
    public function find(Server $server, ISO $iso): ?array
    {
        return Cache::get($this->key($server, $iso));
    }

    /** The task that downloads it to the node, for the next server that wants it there. */
    public function copyTask(Node $node, ISO $iso): ?string
    {
        return Cache::get("iso-copy:{$node->id}:{$iso->id}");
    }

    public function rememberCopy(Node $node, ISO $iso, string $upid): void
    {
        Cache::put("iso-copy:{$node->id}:{$iso->id}", $upid, now()->addHours(self::HOURS));
    }

    private function key(Server $server, ISO $iso): string
    {
        return "pending-mount:{$server->id}:{$iso->id}";
    }
}
