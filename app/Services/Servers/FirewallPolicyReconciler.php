<?php

namespace App\Services\Servers;

use App\Enums\Audit\AuditEvent;
use App\Exceptions\Http\Server\FirewallBusyException;
use App\Exceptions\Http\Server\GuestIdentityException;
use App\Exceptions\Proxmox\RequestException;
use App\Jobs\Middleware\SkipIfNodeIsDown;
use App\Models\AuditLog;
use App\Models\FirewallPolicy;
use App\Models\FirewallPolicySync;
use App\Models\Node;
use App\Models\Server;
use App\Services\Proxmox\Cluster\ProxmoxClusterFirewallClient;
use App\Support\FailureReason;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Brings a node up to date with the firewall policies: the changes made while
 * it was away, and anything changed there by hand. Which policies a node still
 * misses is kept in `firewall_policy_syncs`.
 */
class FirewallPolicyReconciler
{
    /** How long the leftovers of a deleted policy are looked for. */
    private const DELETED_POLICY_DAYS = 30;

    public function __construct(
        private FirewallPolicyService $policies,
        private ProxmoxClusterFirewallClient $clusterClient,
    ) {}

    /**
     * Notes that a policy changed, for the nodes with servers it can reach.
     *
     * @param  list<int>  $nodeIds
     */
    public function request(FirewallPolicy $policy, array $nodeIds): void
    {
        // New rows rather than updated ones: a pass that is already running
        // read the policy before this, and clears only the rows it started with.
        DB::transaction(function () use ($policy, $nodeIds) {
            FirewallPolicySync::query()->where('firewall_policy_id', $policy->id)->whereIn('node_id', $nodeIds)->delete();

            foreach ($nodeIds as $nodeId) {
                FirewallPolicySync::create(['firewall_policy_id' => $policy->id, 'node_id' => $nodeId]);
            }
        });
    }

    /**
     * Puts every policy's group and rows on a node, and takes off what deleted
     * policies left. Returns whether there is nothing left to do.
     */
    public function reconcile(Node $node): bool
    {
        $requested = FirewallPolicySync::query()->where('node_id', $node->id);

        if (SkipIfNodeIsDown::isDown($node) || ! $node->proxiesProxmox()) {
            $requested->update(['error' => null, 'failed_at' => now()]);

            return false;
        }

        $known = $requested->pluck('id');

        try {
            $errors = $this->apply($node);
        } catch (ConnectionException) {
            $requested->update(['error' => null, 'failed_at' => now()]);

            return false;
        }

        FirewallPolicySync::query()->whereKey($known)->delete();

        foreach ($errors as $policyId => $error) {
            $this->recordFailure($policyId, $node, $error);
        }

        return $errors === [];
    }

    /**
     * Notes that a server couldn't be given its policies.
     */
    public function serverFailed(Server $server, ?string $error): void
    {
        foreach (FirewallPolicy::appliedTo($server)->pluck('id') as $policyId) {
            $this->recordFailure($policyId, $server->node, $error);
        }
    }

    /**
     * @return array<int, string> what went wrong, by policy
     *
     * @throws ConnectionException
     */
    private function apply(Node $node): array
    {
        $errors = [];
        $policies = FirewallPolicy::query()->orderBy('id')->get()->keyBy('id');
        $deleted = AuditLog::query()
            ->where('event', AuditEvent::ADMIN_FIREWALL_POLICY_DELETED)
            ->where('created_at', '>', now()->subDays(self::DELETED_POLICY_DAYS))
            ->whereNotIn('subject_id', $policies->keys())
            ->distinct()
            ->pluck('subject_id');

        if ($policies->isEmpty() && $deleted->isEmpty()) {
            return [];
        }

        foreach ($policies as $policy) {
            try {
                $this->policies->syncGroup($policy, $node, create: $this->policies->reachesClusterOf($policy, $node));
            } catch (RequestException $e) {
                $errors[$policy->id] = (string) FailureReason::ofCall($e);
            }
        }

        foreach ($node->servers()->whereNotNull('vmid')->orderBy('id')->get() as $server) {
            if (! $server->hasGuest()) {
                continue;
            }

            $server->setRelation('node', $node);

            try {
                $this->policies->syncServer($server);
            } catch (FirewallBusyException) {
                // Whoever holds it leaves the policies in place.
            } catch (GuestIdentityException) {
                // The VM there isn't the server's, which the server is flagged for.
            } catch (RequestException $e) {
                // A guest that isn't built yet gets its policies when it is.
                if (str_contains($e->getMessage(), 'does not exist')) {
                    continue;
                }

                foreach (FirewallPolicy::appliedTo($server)->pluck('id') as $policyId) {
                    $errors[$policyId] ??= "{$server->name}: ".FailureReason::ofCall($e);
                }
            }
        }

        if ($deleted->isNotEmpty()) {
            $this->removeDeleted($node, $deleted->all());
        }

        return $errors;
    }

    /**
     * Removes the groups of deleted policies. Another panel can use the same
     * cluster and number its policies the same way, so a group goes only when
     * its comment has a name the policy had here.
     *
     * @param  list<int>  $policyIds
     *
     * @throws ConnectionException
     */
    private function removeDeleted(Node $node, array $policyIds): void
    {
        try {
            $comments = $this->clusterClient->setNode($node)->getGroupComments();

            foreach ($policyIds as $policyId) {
                $group = FirewallPolicy::groupNameFor($policyId);

                if (! array_key_exists($group, $comments)) {
                    continue;
                }

                $names = AuditLog::query()
                    ->where('subject_type', (new FirewallPolicy)->getMorphClass())
                    ->where('subject_id', $policyId)
                    ->get()
                    ->map(fn (AuditLog $log): string => FirewallPolicyService::groupComment((string) $log->properties->get('name')));

                if ($names->contains($comments[$group])) {
                    $this->policies->deleteGroup($group, $node);
                }
            }
        } catch (RequestException $e) {
            Log::warning("Couldn't remove a deleted firewall policy's group through node {$node->id}", ['error' => $e->getMessage()]);
        }
    }

    private function recordFailure(int $policyId, Node $node, ?string $error): void
    {
        // Deleted since.
        if (! FirewallPolicy::query()->whereKey($policyId)->exists()) {
            return;
        }

        FirewallPolicySync::query()->updateOrCreate(
            ['firewall_policy_id' => $policyId, 'node_id' => $node->id],
            ['error' => $error === null ? null : mb_substr(trim($error), 0, 255), 'failed_at' => now()],
        );
    }
}
