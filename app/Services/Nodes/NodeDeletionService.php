<?php

namespace App\Services\Nodes;

use App\Enums\Audit\AuditEvent;
use App\Enums\Server\ServerLifecycle;
use App\Exceptions\Http\RefusedException;
use App\Facades\Audit;
use App\Models\Node;
use App\Models\Server;
use App\Models\ServerMigrationTransfer;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * Deleting a node from Convoy. Nothing here contacts the node.
 *
 * A node with servers is refused unless the deletion is forced. Forcing is for
 * a node that is gone, such as one whose Proxmox was reinstalled, where none of
 * its servers can be deleted the normal way. Each server is removed the way a
 * deletion without a purge removes one: its addresses go back to their pools,
 * and its VM, disks and backups are left wherever they are. Each one is
 * audited, so webhooks see a deletion per server, not only the node's.
 */
class NodeDeletionService
{
    public function __construct(private ConnectionInterface $connection) {}

    public function handle(Node $node, bool $force = false): void
    {
        $this->connection->transaction(function () use ($node, $force): void {
            $node = Node::query()->lockForUpdate()->findOrFail($node->id);
            $count = $node->servers()->count();

            if ($count > 0 && ! $force) {
                throw RefusedException::conflict(
                    'node_has_servers',
                    __('This node cannot be deleted with servers still associated.'),
                );
            }

            // A migration's other end is a live guest on another node. Deleting this end
            // while it runs would leave that guest to a migration with nothing to talk to.
            $migrating = Server::query()
                ->where('lifecycle', ServerLifecycle::MIGRATING->value)
                ->where(fn ($query) => $query
                    ->where('node_id', $node->id)
                    ->orWhereIn('id', $this->transfers($node)->select('server_id')))
                ->exists();

            if ($migrating) {
                throw RefusedException::conflict(
                    'node_migration_running',
                    __('A server is migrating to or from this node. Wait for the migration to finish or fail first.'),
                );
            }

            $node->servers()->lazyById()->each(function (Server $server): void {
                $server->delete();

                Audit::record(
                    AuditEvent::ADMIN_SERVER_DELETED,
                    subject: $server,
                    properties: [
                        'name' => $server->name,
                        'uuid' => $server->uuid,
                        'no_purge' => true,
                        'node_deleted' => true,
                    ],
                );
            });

            // Finished migrations of servers now on other nodes. The foreign keys refuse to
            // let a node go while any names it, and they are only history once it is gone.
            $this->transfers($node)->delete();

            $properties = ['name' => $node->name, 'fqdn' => $node->fqdn];

            $node->delete();

            Audit::record(
                AuditEvent::ADMIN_NODE_DELETED,
                subject: $node,
                properties: $force ? [...$properties, 'forced' => true, 'servers_deleted' => $count] : $properties,
            );
        });
    }

    /**
     * @return Builder<ServerMigrationTransfer>
     */
    private function transfers(Node $node)
    {
        return ServerMigrationTransfer::query()
            ->where(fn ($query) => $query
                ->where('source_node_id', $node->id)
                ->orWhere('destination_node_id', $node->id));
    }
}
