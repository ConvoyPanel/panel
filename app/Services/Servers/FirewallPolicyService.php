<?php

namespace App\Services\Servers;

use App\Data\Server\Proxmox\Firewall\FirewallRuleData;
use App\Enums\Node\NodeStatus;
use App\Exceptions\Http\Server\FirewallBusyException;
use App\Exceptions\Http\Server\GuestIdentityException;
use App\Exceptions\Proxmox\RequestException;
use App\Jobs\Server\SyncServerFirewallPoliciesJob;
use App\Models\Cluster;
use App\Models\FirewallPolicy;
use App\Models\Node;
use App\Models\Server;
use App\Services\Proxmox\Cluster\ProxmoxClusterFirewallClient;
use App\Services\Proxmox\Server\ProxmoxFirewallClient;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Collection;

/**
 * Puts firewall policies into Proxmox: each policy's security group in the
 * clusters it reaches, and the `GROUP` rows at the top of each covered
 * server's ruleset.
 *
 * Both writes compare what Proxmox has with what it should have and change
 * nothing when they match, so a sync can run as often as anything changes.
 */
class FirewallPolicyService
{
    /**
     * The comment of a rule that is still being put in place. It's off until
     * then, so one that keeps this was left by a change that never finished.
     */
    public const UNFINISHED = 'Convoy is adding this rule';

    public function __construct(
        private ProxmoxClusterFirewallClient $clusterClient,
        private ProxmoxFirewallClient $serverClient,
        private FirewallRulesetLock $lock,
    ) {}

    /**
     * Gives a server's ruleset exactly the `GROUP` rows of the policies that
     * apply to it, at the top and in order, and removes unfinished rules.
     *
     * @throws FirewallBusyException
     * @throws GuestIdentityException
     * @throws RequestException
     * @throws ConnectionException
     */
    public function syncServer(Server $server): void
    {
        $this->lock->run($server, fn () => $this->pin($server));
    }

    /**
     * {@see syncServer()} for a caller that already holds the server's
     * {@see FirewallRulesetLock}.
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    public function pin(Server $server): void
    {
        $policies = FirewallPolicy::appliedTo($server)->get();

        if ($policies->isNotEmpty()) {
            $groups = $this->clusterClient->setNode($server->node)->getGroups();

            $policies
                ->reject(fn (FirewallPolicy $policy): bool => in_array($policy->groupName(), $groups, true))
                ->each(fn (FirewallPolicy $policy) => $this->syncGroup($policy, $server->node));
        }

        $wanted = $policies->map(fn (FirewallPolicy $policy): string => $policy->groupName())->values()->all();

        $this->serverClient->setServer($server);
        $rules = $this->serverClient->getRawRules();

        $inPlace = $this->hasPolicyRows($rules, $wanted);
        $stale = array_filter(
            $rules,
            fn (array $rule): bool => self::isUnfinished($rule) || (! $inPlace && self::isPolicyRow($rule)),
        );
        $added = $inPlace ? [] : $wanted;

        // The new rows go in before the old ones come out, so the server is
        // never without a policy. A new rule always lands at the top, so the
        // last one added ends up first.
        foreach (array_reverse($added) as $group) {
            $this->serverClient->createRule([
                'type' => 'group',
                'action' => $group,
                'enable' => 1,
                'comment' => 'Convoy firewall policy',
            ]);
        }

        // Highest first, so each delete leaves the positions below it as they were.
        foreach (array_reverse($stale) as $rule) {
            $this->serverClient->deleteRule((int) $rule['pos'] + count($added));
        }
    }

    /**
     * Where the first rule of the client's own goes: under every policy row,
     * and under any other `GROUP` rows an operator put at the top.
     *
     * @param  list<array<string, mixed>>  $rules  as {@see ProxmoxFirewallClient::getRawRules()} returns them
     */
    public static function firstClientPosition(array $rules): int
    {
        $first = 0;
        $leading = true;

        foreach ($rules as $index => $rule) {
            $leading = $leading && ($rule['type'] ?? null) === 'group';

            if ($leading || self::isPolicyRow($rule)) {
                $first = $index + 1;
            }
        }

        return $first;
    }

    /**
     * Whether something is left to put right: a rule above a policy, or one
     * that was never finished.
     *
     * @param  list<array<string, mixed>>  $rules  as {@see ProxmoxFirewallClient::getRawRules()} returns them
     */
    public static function needsRepair(array $rules): bool
    {
        $aboveClient = array_slice($rules, 0, self::firstClientPosition($rules));

        return collect($aboveClient)->contains(fn (array $rule): bool => ($rule['type'] ?? null) !== 'group')
            || collect($rules)->contains(fn (array $rule): bool => self::isUnfinished($rule));
    }

    /**
     * @param  array<string, mixed>  $rule  a raw Proxmox rule
     */
    public static function isUnfinished(array $rule): bool
    {
        return ($rule['comment'] ?? null) === self::UNFINISHED && (int) ($rule['enable'] ?? 1) === 0;
    }

    /**
     * Makes the policy's security group in a node's cluster, or puts its
     * rules back when they differ from the policy's. With `$create` off, a
     * cluster without the group is left without it.
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    public function syncGroup(FirewallPolicy $policy, Node $through, bool $create = true): void
    {
        $this->lock->runForGroups($through, fn () => $this->writeGroup($policy, $through, $create));
    }

    /** The comment of a policy's group, which is all Proxmox shows of the policy's name. */
    public static function groupComment(string $name): string
    {
        return 'Convoy: '.$name;
    }

    /**
     * @throws RequestException
     * @throws ConnectionException
     */
    private function writeGroup(FirewallPolicy $policy, Node $through, bool $create): void
    {
        $this->clusterClient->setNode($through);
        $group = $policy->groupName();

        if (! in_array($group, $this->clusterClient->getGroups(), true)) {
            if (! $create) {
                return;
            }

            $this->clusterClient->createGroup($group, self::groupComment($policy->name));
        }

        $current = $this->clusterClient->getGroupRules($group);
        $wanted = array_map(fn (FirewallRuleData $rule): array => $rule->toPayload(), $policy->ruleData());

        if ($this->sameRules($current, $wanted)) {
            return;
        }

        // In before the old ones come out, so the group is never empty, and one
        // Proxmox refuses leaves the group as it was.
        $added = 0;

        try {
            foreach (array_reverse($wanted) as $payload) {
                $this->clusterClient->createGroupRule($group, $payload);
                $added++;
            }
        } catch (RequestException $e) {
            for (; $added > 0; $added--) {
                $this->clusterClient->deleteGroupRule($group, 0);
            }

            throw $e;
        }

        foreach (array_reverse($current) as $rule) {
            $this->clusterClient->deleteGroupRule($group, (int) $rule['pos'] + $added);
        }
    }

    /**
     * Removes a deleted policy's group from a cluster. Proxmox refuses while the
     * group still has rules, so they go first.
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    public function deleteGroup(string $group, Node $through): void
    {
        $this->lock->runForGroups($through, function () use ($group, $through) {
            $this->clusterClient->setNode($through);

            if (! in_array($group, $this->clusterClient->getGroups(), true)) {
                return;
            }

            foreach (array_reverse($this->clusterClient->getGroupRules($group)) as $rule) {
                $this->clusterClient->deleteGroupRule($group, (int) $rule['pos']);
            }

            $this->clusterClient->deleteGroup($group);
        });
    }

    /**
     * Queues a sync for every built server in the list.
     *
     * @param  iterable<int>  $serverIds
     */
    public function queueServers(iterable $serverIds): void
    {
        foreach ($serverIds as $id) {
            SyncServerFirewallPoliciesJob::dispatch($id);
        }
    }

    /**
     * The built servers a change to this policy can reach.
     *
     * @return list<int>
     */
    public function serverIdsInScope(FirewallPolicy $policy): array
    {
        return $policy->serversInScope()->whereNotNull('vmid')->pluck('id')->all();
    }

    /** Whether the policy covers a server anywhere in this node's cluster. */
    public function reachesClusterOf(FirewallPolicy $policy, Node $member): bool
    {
        return $policy->nodesInScope()->where('cluster_id', $member->cluster_id)->exists();
    }

    /**
     * One reachable member of every cluster.
     *
     * @return Collection<int, Node>
     */
    public function nodesInEveryCluster(): Collection
    {
        return Cluster::query()
            ->with('nodes')
            ->get()
            ->map(fn (Cluster $cluster): ?Node => $this->reachableNode($cluster))
            ->filter()
            ->values();
    }

    private function reachableNode(Cluster $cluster): ?Node
    {
        return $cluster->nodes->first(
            fn (Node $node): bool => $node->currentStatus() === NodeStatus::ONLINE && $node->proxiesProxmox(),
        );
    }

    /**
     * @param  array<string, mixed>  $rule  a raw Proxmox rule
     */
    private static function isPolicyRow(array $rule): bool
    {
        return ($rule['type'] ?? null) === 'group' && FirewallPolicy::isGroupName($rule['action'] ?? null);
    }

    /**
     * Whether the ruleset opens with exactly these policy rows, in this order,
     * and has none anywhere else.
     *
     * @param  list<array<string, mixed>>  $rules
     * @param  list<string>  $wanted
     */
    private function hasPolicyRows(array $rules, array $wanted): bool
    {
        $leading = array_slice($rules, 0, count($wanted));
        $rows = array_filter($rules, fn (array $rule): bool => self::isPolicyRow($rule));

        return count($rows) === count($wanted)
            && array_column($leading, 'action') === $wanted
            && collect($leading)->every(fn (array $rule): bool => self::isPolicyRow($rule) && (int) ($rule['enable'] ?? 1) === 1);
    }

    /**
     * Whether a group's rules, as Proxmox returns them, are these payloads in
     * this order. Only the keys Convoy writes are compared.
     *
     * @param  list<array<string, mixed>>  $current
     * @param  list<array<string, mixed>>  $wanted
     */
    private function sameRules(array $current, array $wanted): bool
    {
        if (count($current) !== count($wanted)) {
            return false;
        }

        $keys = ['type', 'action', 'enable', ...array_values(FirewallRuleData::OPTIONAL_KEYS)];

        foreach ($wanted as $index => $payload) {
            foreach ($keys as $key) {
                $have = $current[$index][$key] ?? null;
                $want = $payload[$key] ?? null;

                if ($key === 'enable') {
                    $have = (int) ($have ?? 1);
                    $want = (int) ($want ?? 1);
                }

                if ((string) $have !== (string) $want) {
                    return false;
                }
            }
        }

        return true;
    }
}
