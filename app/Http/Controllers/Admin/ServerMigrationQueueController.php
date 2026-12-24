<?php

namespace App\Http\Controllers\Admin;

use App\Enums\Audit\AuditEvent;
use App\Exceptions\Http\RefusedException;
use App\Http\Requests\Admin\Servers\QueueMigrationsRequest;
use App\Models\Node;
use App\Models\Server;
use App\Models\User;
use App\Services\Servers\MigrationQueueService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

/**
 * Moving several servers to one node, one after another. What the move does to
 * each of them is {@see ServerMigrationController::show()}'s to say.
 *
 * {@see MigrationQueueService} records AuditEvent::ADMIN_SERVER_MIGRATION_QUEUED
 * and AuditEvent::ADMIN_SERVER_MIGRATION_CANCELED, and
 * {@see AuditEvent::ADMIN_SERVER_MIGRATED} when one starts to move.
 */
class ServerMigrationQueueController
{
    public function __construct(private MigrationQueueService $queue) {}

    public function store(QueueMigrationsRequest $request): Response
    {
        $target = Node::findOrFail($request->validated('node_id'));

        if (! $target->is_accepting_servers) {
            throw RefusedException::conflict('node_not_accepting_servers', __("This node isn't taking new servers."));
        }

        $uuids = $request->validated('servers');
        $storageId = $request->validated('storage_id');
        $interfaceId = $request->validated('network_interface_id');

        if ($storageId !== null && ! $target->storages()->whereKey($storageId)->exists()) {
            throw ValidationException::withMessages(['storage_id' => __("That storage isn't on :node.", ['node' => $target->display_name])]);
        }

        if ($interfaceId !== null && ! $target->networkInterfaces()->whereKey($interfaceId)->exists()) {
            throw ValidationException::withMessages(['network_interface_id' => __("That network isn't on :node. Pick another one.", ['node' => $target->display_name])]);
        }

        $servers = Server::query()
            ->whereIn('uuid', $uuids)
            ->where('node_id', '!=', $target->id)
            ->with('node')
            ->get()
            ->sortBy(fn (Server $server) => array_search($server->uuid, $uuids, true))
            ->values();

        if ($servers->isEmpty()) {
            throw ValidationException::withMessages(['node_id' => __('The servers are already on :node.', ['node' => $target->display_name])]);
        }

        $user = $request->user();

        $this->queue->add(
            $servers,
            $target,
            $storageId,
            $interfaceId,
            (bool) $request->validated('acknowledge_address_change', false),
            $user instanceof User ? $user : null,
        );

        return response()->noContent();
    }

    /** Takes servers that still wait out of the queue. One that is moving goes on; its own page cancels it. */
    public function destroy(Request $request): Response
    {
        $validated = $request->validate([
            'servers' => ['required', 'array', 'min:1', 'max:'.QueueMigrationsRequest::MAX_SERVERS],
            'servers.*' => ['uuid', 'distinct'],
        ]);

        $this->queue->remove($validated['servers']);

        return response()->noContent();
    }
}
