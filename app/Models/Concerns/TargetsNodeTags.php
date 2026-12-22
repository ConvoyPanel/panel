<?php

namespace App\Models\Concerns;

use App\Models\Node;
use App\Models\Server;
use Illuminate\Database\Eloquent\Builder;

/**
 * An admin policy that covers every node, or the nodes carrying every one of
 * its tags. Expects `applies_to_all_nodes` and a `node_tags` list.
 *
 * @property bool $applies_to_all_nodes
 * @property list<string> $node_tags
 */
trait TargetsNodeTags
{
    /**
     * Policies that cover a node: every panel-wide one, and the tagged ones
     * whose every tag the node carries.
     *
     * @param  Builder<static>  $query
     */
    public function scopeCoveringNode(Builder $query, Node $node): void
    {
        $query->where(fn (Builder $query) => $query
            ->where('applies_to_all_nodes', true)
            ->orWhere(fn (Builder $query) => $query
                ->whereRaw('jsonb_array_length(node_tags) > 0')
                ->whereRaw('node_tags <@ ?::jsonb', [json_encode($node->tags ?? [])])));
    }

    /**
     * The servers on the nodes this policy covers, before any exception.
     *
     * @return Builder<Server>
     */
    public function serversInScope(): Builder
    {
        $query = Server::query();

        if ($this->applies_to_all_nodes) {
            return $query;
        }

        // A policy with no tags left covers nothing, not everything.
        if ($this->node_tags === []) {
            return $query->whereRaw('false');
        }

        return $query->whereIn('node_id', Node::query()
            ->select('id')
            ->whereJsonContains('tags', $this->node_tags));
    }

    public function coversNode(Node $node): bool
    {
        if ($this->applies_to_all_nodes) {
            return true;
        }

        return $this->node_tags !== []
            && array_diff($this->node_tags, $node->tags ?? []) === [];
    }

    public function covers(Server $server): bool
    {
        return $this->coversNode($server->node);
    }
}
