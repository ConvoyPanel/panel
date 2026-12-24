<?php

namespace App\Http\Controllers\Admin\Nodes;

use App\Data\Node\NodeData;
use App\Data\PaginationMeta;
use App\Enums\Admin\AdminPermission;
use App\Enums\Audit\AuditEvent;
use App\Enums\Node\NodeStatus;
use App\Enums\Node\NodeUpdateKind;
use App\Facades\Audit;
use App\Http\Requests\Admin\Nodes\PatchNodeRequest;
use App\Http\Requests\Admin\Nodes\UpdateNodeRequest;
use App\Jobs\Node\PollNodeStatusJob;
use App\Models\Filters\FiltersExactTyped;
use App\Models\Filters\FiltersNodeUpdates;
use App\Models\Filters\FiltersNodeWildcard;
use App\Models\Filters\SearchTerm;
use App\Models\FirewallPolicy;
use App\Models\Node;
use App\Models\Sorts\SortsByExpression;
use App\Services\Anchor\AnchorEnrollmentService;
use App\Services\Anchor\ClusterCaService;
use App\Services\Nodes\NodeAddressMemory;
use App\Services\Nodes\NodeDeletionService;
use App\Services\Servers\FirewallPolicyService;
use App\Support\Admin\AdminPermissions;
use App\Support\Api\QueryBuilder;
use App\Support\PerPage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\QueryBuilder\AllowedFilter;

class NodeController
{
    public function index(Request $request)
    {
        $nodes = QueryBuilder::for(Node::query()->forList())
            ->allowedFilters([
                AllowedFilter::custom('*', new FiltersNodeWildcard),
                AllowedFilter::custom('id', FiltersExactTyped::bigint()),
                'display_name',
                'fqdn',
                // Nodes carrying every tag given: `filter[tags]=fra,nvme`.
                AllowedFilter::callback('tags', function ($query, $value) {
                    foreach ((array) $value as $tag) {
                        $query->whereJsonContains('tags', Str::lower(SearchTerm::from($tag)));
                    }
                }),
                // Nodes with an update for Anchor or Proxmox VE: `filter[updates]=anchor`.
                AllowedFilter::custom('updates', new FiltersNodeUpdates),
                AllowedFilter::custom('relay_id', FiltersExactTyped::bigint())->nullable(),
                // The node a host became by enrolling with this key, which is
                // how the enroll page sees it arrive.
                AllowedFilter::custom('agent_enrollment_key_id', FiltersExactTyped::bigint()),
                // Nodes with no agent installed -- the v4 shape, and the thing
                // the nodes list nudges an operator to finish.
                AllowedFilter::callback(
                    'unlinked',
                    fn ($query, $value) => filter_var($value, FILTER_VALIDATE_BOOLEAN)
                        ? $query->whereNull('agent_uuid')
                        : $query->whereNotNull('agent_uuid'),
                ),
            ])
            ->defaultSort('id')
            ->allowedSorts([
                'id',
                SortsByExpression::text('display_name', 'nodes.display_name'),
                SortsByExpression::text('fqdn', 'nodes.fqdn'),
                // Unreachable first, then unknown, then online. An old check reads as unknown, as
                // in Node::currentStatus().
                SortsByExpression::named(
                    'status',
                    'case when nodes.status_checked_at is null or nodes.status_checked_at < ? then 1 '
                    .'when nodes.status = ? then 0 when nodes.status = ? then 2 else 1 end',
                    [
                        now()->subMinutes(Node::STATUS_TTL_MINUTES),
                        NodeStatus::UNREACHABLE->value,
                        NodeStatus::ONLINE->value,
                    ],
                ),
                // The share allocated to servers, as the meter draws it.
                SortsByExpression::named(
                    'memory',
                    '(select coalesce(sum(servers.memory), 0) from servers where servers.node_id = nodes.id)::float '
                    .'/ nullif(nodes.memory, 0)',
                ),
            ])
            ->paginate(PerPage::from($request))->appends(
                $request->query(),
            );

        return PaginationMeta::paginate($nodes, NodeData::class);
    }

    /**
     * Every tag in use, for suggesting one while tagging a node.
     *
     * @response array{data: list<string>}
     */
    public function tags()
    {
        return [
            'data' => DB::table('nodes')
                ->selectRaw('DISTINCT jsonb_array_elements_text(tags) AS tag')
                ->orderBy('tag')
                ->pluck('tag'),
        ];
    }

    /**
     * How many nodes have an update, by what it is for.
     */
    /** @response array{data: array<string, int>} */
    public function updates()
    {
        return [
            'data' => collect(NodeUpdateKind::cases())->mapWithKeys(fn (NodeUpdateKind $kind) => [
                $kind->value => Node::query()
                    ->where(fn ($query) => FiltersNodeUpdates::whereOutdated($query, $kind))
                    ->count(),
            ]),
        ];
    }

    public function show(Node $node, NodeAddressMemory $addresses)
    {
        $node->append(['memory_allocated', 'cpu_allocated'])
            ->loadCount('servers');

        $data = NodeData::from($node);
        $data->addressInUse = $addresses->inUse($node);

        return $data;
    }

    public function update(UpdateNodeRequest $request, Node $node, FirewallPolicyService $policies)
    {
        return $this->save($request, $node, $policies);
    }

    /** Changes the fields that are given, such as whether the node takes new servers. */
    public function patch(PatchNodeRequest $request, Node $node, FirewallPolicyService $policies)
    {
        return $this->save($request, $node, $policies);
    }

    private function save(UpdateNodeRequest $request, Node $node, FirewallPolicyService $policies): NodeData
    {
        $node->fill($request->validated());
        $node->save();

        // Tags decide which firewall policies reach the node's servers.
        if ($node->wasChanged('tags') && FirewallPolicy::query()->exists()) {
            $policies->queueServers($node->servers()->whereNotNull('vmid')->pluck('id'));
        }

        // The last check was about the old address, or the old way of checking it.
        if ($node->wasChanged(['fqdn', 'name', 'should_verify_tls'])) {
            PollNodeStatusJob::dispatch($node->id);
        }

        // Record which fields moved, never their values.
        Audit::record(
            AuditEvent::ADMIN_NODE_UPDATED,
            subject: $node,
            properties: ['name' => $node->name, 'changed' => $node->getChangedAttributeNames()],
        );

        $node->append(['memory_allocated', 'cpu_allocated'])
            ->loadCount('servers');

        return NodeData::from($node);
    }

    /**
     * A fresh install command for the agent on this host.
     *
     * Serves both jobs: installing an agent on a node that has never had one
     * (a node carried over from v4), and re-keying one that has.
     */
    public function agentEnrollment(Node $node, AnchorEnrollmentService $enrollment)
    {
        $details = $enrollment->issue($node);

        Audit::record(
            AuditEvent::ADMIN_ANCHOR_ENROLLMENT_ROTATED,
            subject: $node,
            properties: ['name' => $node->display_name],
        );

        return $details;
    }

    /**
     * Trusts the cluster CA held for this node: one its agent reported that
     * the panel couldn't verify over a connection its saved CA checks.
     */
    public function approveClusterCa(Node $node, ClusterCaService $clusterCa, NodeAddressMemory $addresses)
    {
        $clusterCa->approve($node);

        // 200, not the 201 a POST gets by default: nothing was created.
        return response()->json(['data' => $this->show($node, $addresses)]);
    }

    /**
     * `force` deletes the node's servers with it, from Convoy only. It is for a node that is
     * gone, and the dialog that sends it lists what can end up out of sync. Deleting the servers
     * takes the permission that deleting them one by one takes.
     */
    public function destroy(Request $request, Node $node, NodeDeletionService $deletion)
    {
        $request->validate(['force' => ['sometimes', 'boolean']]);

        $force = $request->boolean('force');

        if ($force && $node->servers()->exists()) {
            AdminPermissions::require($request, AdminPermission::SERVERS_MANAGE);
        }

        // A server that was added since is refused below, not deleted.
        $deletion->handle($node, $force && AdminPermissions::heldBy($request, AdminPermission::SERVERS_MANAGE));

        return response()->noContent();
    }
}
