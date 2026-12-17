<?php

namespace App\Http\Controllers\Admin\Nodes;

use App\Data\Node\NodeData;
use App\Data\PaginationMeta;
use App\Enums\Audit\AuditEvent;
use App\Facades\Audit;
use App\Http\Requests\Admin\Nodes\UpdateNodeRequest;
use App\Models\Filters\FiltersExactTyped;
use App\Models\Filters\FiltersNodeWildcard;
use App\Models\Node;
use App\Services\Anchor\AnchorEnrollmentService;
use App\Services\Anchor\ClusterCaService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

class NodeController
{
    public function index(Request $request)
    {
        $nodes = QueryBuilder::for(Node::query()->with('cluster'))
            ->withCount(['servers'])
            // Summed here rather than by the accessors, which would load every node's servers.
            ->withSum('servers as servers_sum_memory', 'memory')
            ->withSum('servers as servers_sum_cpu', 'cpu')
            ->allowedFilters([
                AllowedFilter::custom('*', new FiltersNodeWildcard),
                AllowedFilter::custom('id', FiltersExactTyped::bigint()),
                'display_name',
                'fqdn',
                // Nodes carrying every tag given: `filter[tags]=fra,nvme`.
                AllowedFilter::callback('tags', function ($query, $value) {
                    foreach ((array) $value as $tag) {
                        $query->whereJsonContains('tags', Str::lower((string) $tag));
                    }
                }),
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
            ->paginate(min($request->query('per_page', 50), 100))->appends(
                $request->query(),
            );

        return PaginationMeta::paginate($nodes, NodeData::class);
    }

    /**
     * Every tag in use, for suggesting one while tagging a node.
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

    public function show(Node $node)
    {
        $node->append(['memory_allocated', 'cpu_allocated'])
            ->loadCount('servers');

        return NodeData::from($node);
    }

    public function update(UpdateNodeRequest $request, Node $node)
    {
        $node->fill($request->validated());
        $node->save();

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
    public function approveClusterCa(Node $node, ClusterCaService $clusterCa)
    {
        $clusterCa->approve($node);

        // 200, not the 201 a POST gets by default: nothing was created.
        return response()->json(['data' => $this->show($node)]);
    }

    public function destroy(Node $node)
    {
        $node->loadCount('servers');

        if ($node->servers_count > 0) {
            throw new AccessDeniedHttpException(
                'This node cannot be deleted with servers still associated.',
            );
        }

        $properties = ['name' => $node->name, 'fqdn' => $node->fqdn];

        $node->delete();

        Audit::record(AuditEvent::ADMIN_NODE_DELETED, subject: $node, properties: $properties);

        return response()->noContent();
    }
}
