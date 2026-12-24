<?php

namespace App\Http\Controllers\Admin;

use App\Data\Server\Firewall\FirewallPolicyData;
use App\Enums\Audit\AuditEvent;
use App\Facades\Audit;
use App\Http\Requests\Admin\FirewallPolicies\FirewallPolicyRequest;
use App\Jobs\Server\SyncFirewallPolicyJob;
use App\Models\Cluster;
use App\Models\FirewallPolicy;
use App\Models\Node;
use App\Models\Server;
use App\Services\Servers\FirewallPolicyService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/**
 * Panel-wide and tagged firewall policies.
 *
 * Not paginated: a panel has a handful of these, and the list's filter counts
 * need all of them anyway. Every write queues a sync that puts the change into
 * Proxmox, so the response comes back before the servers have it.
 */
class FirewallPolicyController
{
    public function __construct(private FirewallPolicyService $service) {}

    public function index(Request $request)
    {
        $node = $request->integer('filter.node') ? Node::query()->findOrFail($request->integer('filter.node')) : null;

        $policies = FirewallPolicy::query()
            ->when($node, fn ($query, Node $node) => $query->coveringNode($node))
            // The order they are checked in: the first rule that matches wins.
            ->narrowestFirst()
            ->get();

        return [
            'data' => $policies->map(fn (FirewallPolicy $policy) => FirewallPolicyData::fromModel($policy)),
            'meta' => ['unenforced' => $this->unenforced($policies)],
        ];
    }

    public function store(FirewallPolicyRequest $request)
    {
        $policy = DB::transaction(function () use ($request) {
            $policy = FirewallPolicy::create($request->attributesForPolicy());
            $this->syncExemptions($policy, $request);

            return $policy;
        });

        SyncFirewallPolicyJob::dispatch($policy->id, $this->service->serverIdsInScope($policy));

        Audit::record(
            AuditEvent::ADMIN_FIREWALL_POLICY_CREATED,
            subject: $policy,
            properties: ['name' => $policy->name],
        );

        return FirewallPolicyData::fromModel($policy);
    }

    public function show(FirewallPolicy $firewallPolicy)
    {
        return FirewallPolicyData::fromModel($firewallPolicy);
    }

    public function update(FirewallPolicyRequest $request, FirewallPolicy $firewallPolicy)
    {
        $before = $this->service->serverIdsInScope($firewallPolicy);

        DB::transaction(function () use ($request, $firewallPolicy) {
            $firewallPolicy->update($request->attributesForPolicy());
            $this->syncExemptions($firewallPolicy, $request);
        });

        $after = $this->service->serverIdsInScope($firewallPolicy);

        SyncFirewallPolicyJob::dispatch($firewallPolicy->id, array_values(array_unique([...$before, ...$after])));

        Audit::record(
            AuditEvent::ADMIN_FIREWALL_POLICY_UPDATED,
            subject: $firewallPolicy,
            properties: [
                'name' => $firewallPolicy->name,
                'changed' => [
                    ...$firewallPolicy->getChangedAttributeNames(),
                    ...($request->has('exempt_servers') ? ['exempt_servers'] : []),
                ],
            ],
        );

        return FirewallPolicyData::fromModel($firewallPolicy);
    }

    /**
     * The sync takes the policy's rows off its servers and then removes its
     * security group from every cluster.
     */
    public function destroy(FirewallPolicy $firewallPolicy): Response
    {
        $name = $firewallPolicy->name;
        $servers = $this->service->serverIdsInScope($firewallPolicy);

        $firewallPolicy->delete();

        SyncFirewallPolicyJob::dispatch($firewallPolicy->id, $servers);

        Audit::record(
            AuditEvent::ADMIN_FIREWALL_POLICY_DELETED,
            subject: $firewallPolicy,
            properties: ['name' => $name],
        );

        return response()->noContent();
    }

    /**
     * Sets the servers the request exempts, keeping each client's choice to
     * turn the policy off on their own server. A policy for tagged servers has
     * no exemptions, so one that becomes that drops those it had.
     */
    private function syncExemptions(FirewallPolicy $policy, FirewallPolicyRequest $request): void
    {
        if (! $request->has('exempt_servers') && ! $policy->targetsServerTags()) {
            return;
        }

        $exempt = Server::query()->whereIn('uuid', $request->validated('exempt_servers', []))->pluck('id')->all();

        $policy->servers()->newPivotQuery()->whereNotIn('server_id', $exempt)->update(['is_exempt' => false]);
        $policy->servers()->newPivotQuery()->where('is_exempt', false)->where('is_turned_off', false)->delete();

        foreach ($exempt as $id) {
            $policy->servers()->syncWithoutDetaching([$id => ['is_exempt' => true]]);
        }
    }

    /**
     * Clusters with the datacenter firewall off where a running policy covers
     * servers, which Proxmox ignores their firewall rules on.
     *
     * @param  iterable<FirewallPolicy>  $policies
     * @return list<array{cluster_id: int, name: string, node_id: int, server_count: int}>
     */
    private function unenforced(iterable $policies): array
    {
        $running = collect($policies)->where('is_enabled', true);

        if ($running->isEmpty()) {
            return [];
        }

        $covered = $running->flatMap(fn (FirewallPolicy $policy) => $policy->nodesInScope()->pluck('id'))->unique();

        return Cluster::query()
            ->where('firewall_enforced', false)
            ->with('nodes')
            ->orderBy('id')
            ->get()
            ->map(function (Cluster $cluster) use ($running, $covered) {
                $nodes = $cluster->nodes->whereIn('id', $covered);

                if ($nodes->isEmpty()) {
                    return null;
                }

                return [
                    'cluster_id' => $cluster->id,
                    'name' => $cluster->name ?? $nodes->first()->display_name,
                    'node_id' => $nodes->first()->id,
                    'server_count' => Server::query()
                        ->whereIn('node_id', $nodes->pluck('id'))
                        ->where(fn (Builder $query) => $running->each(
                            fn (FirewallPolicy $policy) => $query->orWhere(fn (Builder $query) => $policy->limitToScope($query)),
                        ))
                        ->count(),
                ];
            })
            ->filter()
            ->values()
            ->all();
    }
}
