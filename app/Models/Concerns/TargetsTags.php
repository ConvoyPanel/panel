<?php

namespace App\Models\Concerns;

use App\Models\Node;
use App\Models\Server;
use Illuminate\Database\Eloquent\Builder;

/**
 * An admin policy that covers every server, the servers on the nodes carrying
 * every one of its node tags, or the servers carrying every one of its server
 * tags. Expects `applies_to_all_nodes`, and `node_tags` and `server_tags`
 * lists of which at most one is filled.
 *
 * @property bool $applies_to_all_nodes
 * @property list<string> $node_tags
 * @property list<string> $server_tags
 */
trait TargetsTags
{
    /**
     * Policies that cover a server: every panel-wide one, and the tagged ones
     * whose every tag it or its node carries.
     *
     * @param  Builder<static>  $query
     */
    public function scopeCoveringServer(Builder $query, Server $server): void
    {
        $query->where(fn (Builder $query) => $query
            ->where('applies_to_all_nodes', true)
            ->orWhere(fn (Builder $query) => $query
                ->whereRaw('jsonb_array_length(node_tags) > 0')
                ->whereRaw('node_tags <@ ?::jsonb', [json_encode($server->node->tags ?? [])]))
            ->orWhere(fn (Builder $query) => $query
                ->whereRaw('jsonb_array_length(server_tags) > 0')
                ->whereRaw('server_tags <@ ?::jsonb', [json_encode($server->tags ?? [])])));
    }

    /**
     * Policies with something to do on a node: every panel-wide one, those
     * whose every node tag it carries, and those aimed at servers when one of
     * its servers carries the tags.
     *
     * @param  Builder<static>  $query
     */
    public function scopeCoveringNode(Builder $query, Node $node): void
    {
        $query->where(fn (Builder $query) => $query
            ->where('applies_to_all_nodes', true)
            ->orWhere(fn (Builder $query) => $query
                ->whereRaw('jsonb_array_length(node_tags) > 0')
                ->whereRaw('node_tags <@ ?::jsonb', [json_encode($node->tags ?? [])]))
            ->orWhere(fn (Builder $query) => $query
                ->whereRaw('jsonb_array_length(server_tags) > 0')
                ->whereExists(fn ($servers) => $servers
                    ->selectRaw('1')
                    ->from('servers')
                    ->where('servers.node_id', $node->id)
                    ->whereRaw("{$query->getModel()->qualifyColumn('server_tags')} <@ servers.tags"))));
    }

    /**
     * Policies aimed at servers first, then at nodes, then panel-wide.
     *
     * @param  Builder<static>  $query
     */
    public function scopeNarrowestFirst(Builder $query): void
    {
        $query
            ->orderByRaw('CASE WHEN applies_to_all_nodes THEN 2 WHEN jsonb_array_length(server_tags) > 0 THEN 0 ELSE 1 END')
            ->orderBy('id');
    }

    public function targetsServerTags(): bool
    {
        return ! $this->applies_to_all_nodes && $this->server_tags !== [];
    }

    /**
     * The servers this policy covers, before any exception.
     *
     * @return Builder<Server>
     */
    public function serversInScope(): Builder
    {
        $query = Server::query();
        $this->limitToScope($query);

        return $query;
    }

    /**
     * Limits a server query to the servers this policy covers.
     *
     * @param  Builder<Server>  $query
     */
    public function limitToScope(Builder $query): void
    {
        match (true) {
            // Said out loud, so it still widens an `orWhere` group it is put in.
            $this->applies_to_all_nodes => $query->whereRaw('true'),
            $this->server_tags !== [] => $query->whereJsonContains('tags', $this->server_tags),
            $this->node_tags !== [] => $query->whereIn('node_id', Node::query()
                ->select('id')
                ->whereJsonContains('tags', $this->node_tags)),
            // A policy with no tags left covers nothing, not everything.
            default => $query->whereRaw('false'),
        };
    }

    /**
     * The nodes this policy has something to do on: all of them, those with
     * its tags, or those hosting a server with its tags.
     *
     * @return Builder<Node>
     */
    public function nodesInScope(): Builder
    {
        $query = Node::query();

        return match (true) {
            $this->applies_to_all_nodes => $query,
            $this->server_tags !== [] => $query->whereIn('id', $this->serversInScope()->select('node_id')),
            $this->node_tags !== [] => $query->whereJsonContains('tags', $this->node_tags),
            default => $query->whereRaw('false'),
        };
    }

    public function covers(Server $server): bool
    {
        return match (true) {
            $this->applies_to_all_nodes => true,
            $this->server_tags !== [] => array_diff($this->server_tags, $server->tags ?? []) === [],
            $this->node_tags !== [] => array_diff($this->node_tags, $server->node->tags ?? []) === [],
            default => false,
        };
    }
}
