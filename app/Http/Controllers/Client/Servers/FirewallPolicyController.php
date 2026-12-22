<?php

namespace App\Http\Controllers\Client\Servers;

use App\Data\Server\Firewall\ServerFirewallPolicyData;
use App\Enums\Audit\AuditEvent;
use App\Facades\Audit;
use App\Http\Requests\Client\Servers\Firewall\UpdateFirewallPolicyRequest;
use App\Jobs\Server\SyncServerFirewallPoliciesJob;
use App\Models\FirewallPolicy;
use App\Models\Server;
use Illuminate\Support\Collection;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The admin's firewall policies as one server's firewall page shows them, and
 * a client turning one off there where the admin allowed it.
 */
class FirewallPolicyController
{
    public function index(Server $server)
    {
        return ['data' => $this->visible($server)->map(
            fn (FirewallPolicy $policy) => ServerFirewallPolicyData::fromModel($policy, ! $this->isTurnedOff($policy)),
        )->values()];
    }

    public function update(UpdateFirewallPolicyRequest $request, Server $server, FirewallPolicy $firewallPolicy)
    {
        if (! $this->visible($server)->contains('id', $firewallPolicy->id)) {
            throw new NotFoundHttpException;
        }

        $isOn = $request->boolean('is_enabled');

        $firewallPolicy->servers()->syncWithoutDetaching([$server->id => ['is_turned_off' => ! $isOn]]);
        $firewallPolicy->servers()->newPivotQuery()
            ->where('server_id', $server->id)
            ->where('is_exempt', false)
            ->where('is_turned_off', false)
            ->delete();

        SyncServerFirewallPoliciesJob::dispatch($server->id);

        Audit::record(
            AuditEvent::SERVER_FIREWALL_POLICY_UPDATED,
            subject: $server,
            properties: ['policy' => $firewallPolicy->name, 'policy_uuid' => $firewallPolicy->uuid, 'is_enabled' => $isOn],
        );

        return ['data' => ServerFirewallPolicyData::fromModel($firewallPolicy, $isOn)];
    }

    /**
     * The running policies that cover this server and don't exempt it, in the
     * order its ruleset holds them. One the client turned off is still listed,
     * so they can turn it back on.
     *
     * @return Collection<int, FirewallPolicy>
     */
    private function visible(Server $server): Collection
    {
        return FirewallPolicy::query()
            ->where('is_enabled', true)
            ->coveringNode($server->node)
            ->with(['servers' => fn ($query) => $query->whereKey($server->id)])
            ->orderBy('applies_to_all_nodes')
            ->orderBy('id')
            ->get()
            ->reject(fn (FirewallPolicy $policy) => $this->flag($policy, 'is_exempt'));
    }

    private function isTurnedOff(FirewallPolicy $policy): bool
    {
        return $policy->clients_can_disable && $this->flag($policy, 'is_turned_off');
    }

    /** One of this server's flags on the policy, from the pivot row loaded with it. */
    private function flag(FirewallPolicy $policy, string $key): bool
    {
        $server = $policy->servers->first();

        return $server !== null
            && $server->relationLoaded('pivot')
            && (bool) $server->getRelation('pivot')->getAttribute($key);
    }
}
