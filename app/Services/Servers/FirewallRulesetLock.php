<?php

namespace App\Services\Servers;

use App\Exceptions\Http\Server\FirewallBusyException;
use App\Exceptions\Proxmox\RequestException;
use App\Models\Node;
use App\Models\Server;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;

/**
 * One change at a time to a server's firewall rules.
 *
 * A rule's position is its only identity in Proxmox, and a new one takes
 * several calls to put in place. Two changes at once would act on positions the
 * other has already moved, which is how a client's rules could end up above a
 * firewall policy.
 */
class FirewallRulesetLock
{
    /** Outlives any change, and frees itself after a process that was killed. */
    private const EXPIRES_AFTER = 120;

    private const WAIT = 20;

    /**
     * @template T
     *
     * @param  Closure(): T  $change
     * @return T
     *
     * @throws FirewallBusyException
     * @throws RequestException
     * @throws ConnectionException
     */
    public function run(Server $server, Closure $change): mixed
    {
        return $this->hold("server:{$server->id}:firewall-rules", $change);
    }

    /**
     * The same for the security groups of a node's cluster, which its servers
     * and the other nodes share.
     *
     * @template T
     *
     * @param  Closure(): T  $change
     * @return T
     *
     * @throws FirewallBusyException
     * @throws RequestException
     * @throws ConnectionException
     */
    public function runForGroups(Node $node, Closure $change): mixed
    {
        return $this->hold("cluster:{$node->cluster_id}:firewall-groups", $change);
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $change
     * @return T
     *
     * @throws FirewallBusyException
     * @throws RequestException
     * @throws ConnectionException
     */
    private function hold(string $key, Closure $change): mixed
    {
        try {
            return Cache::lock($key, self::EXPIRES_AFTER)->block(self::WAIT, $change);
        } catch (LockTimeoutException) {
            throw new FirewallBusyException;
        }
    }
}
