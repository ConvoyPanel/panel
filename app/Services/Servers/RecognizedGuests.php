<?php

namespace App\Services\Servers;

use App\Models\Server;
use Illuminate\Support\Facades\Cache;

/**
 * The servers whose VM was compared a moment ago, so that the requests of one action ask the node
 * once. Bound once per request or job, see AppServiceProvider.
 */
class RecognizedGuests
{
    private const SECONDS = 30;

    /** Between requests, for reads only: pages ask for graphs and firewall rules again and again. */
    private const READ_SECONDS = 60;

    /** @var array<string, int> */
    private array $until = [];

    public function remember(Server $server): void
    {
        $key = self::key($server);

        $this->until[$key] = now()->getTimestamp() + self::SECONDS;
        Cache::put($key, true, self::READ_SECONDS);
    }

    public function forget(Server $server): void
    {
        $key = self::key($server);

        unset($this->until[$key]);
        Cache::forget($key);
    }

    public function has(Server $server, bool $isWrite): bool
    {
        $key = self::key($server);

        return ($this->until[$key] ?? 0) > now()->getTimestamp() || (! $isWrite && Cache::has($key));
    }

    /** With all that the comparison was made with: a server that moved is compared again. */
    private static function key(Server $server): string
    {
        return "recognized-guest:{$server->id}:{$server->node_id}:{$server->vmid}:{$server->smbios_uuid}";
    }
}
