<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Server\MigrateServerAction;
use App\Data\Server\Deployments\DeploymentData;
use App\Data\Server\Migration\MigrationPlanData;
use App\Data\Server\Migration\MigrationPreviewData;
use App\Enums\Audit\AuditEvent;
use App\Enums\Server\MigrationTransport;
use App\Enums\Server\ServerLifecycle;
use App\Exceptions\Http\RefusedException;
use App\Exceptions\Service\Server\MigrationRefusedException;
use App\Facades\Audit;
use App\Http\Requests\Admin\Servers\MigrateServerRequest;
use App\Models\Node;
use App\Models\Server;
use App\Services\Servers\MigrationCancellationService;
use App\Services\Servers\MigrationQueueService;
use App\Services\Servers\ServerMigrationService;
use App\Services\Servers\UnfinishedMigrationService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/**
 * Moving a server to another node.
 *
 * Read before write, deliberately: `index` draws the picker, `show` resolves
 * one destination down to the addresses the operator will actually see, and
 * only then does `store` commit. The verdict is recomputed on every one of
 * them, so a dialog left open while a pool is detached cannot act on what it
 * was showing.
 */
class ServerMigrationController
{
    public function __construct(
        private ServerMigrationService $migration,
        private MigrateServerAction $action,
        private MigrationCancellationService $cancellation,
        private MigrationQueueService $queue,
        private UnfinishedMigrationService $unfinished,
    ) {}

    /** Every other node, with the verdict for sending this server to it, per transport. */
    public function index(Server $server): MigrationPlanData
    {
        $this->migration->assertMovable($server);

        return $this->migration->plan($server);
    }

    /**
     * One destination, down to the addresses it keeps, loses and gains.
     * `?transport=` picks the row of a member that has two. `?storage_id=` and
     * `?network_interface_id=` say where on it the server goes.
     */
    public function show(Request $request, Server $server, int $destination): MigrationPreviewData
    {
        $this->migration->assertMovable($server);

        $validated = $request->validate([
            'transport' => ['sometimes', 'nullable', Rule::enum(MigrationTransport::class)],
            'storage_id' => 'sometimes|nullable|integer',
            'network_interface_id' => 'sometimes|nullable|integer',
        ]);

        return $this->migration->preview(
            $server,
            Node::findOrFail($destination),
            MigrationTransport::tryFrom((string) ($validated['transport'] ?? '')),
            isset($validated['storage_id']) ? (int) $validated['storage_id'] : null,
            isset($validated['network_interface_id']) ? (int) $validated['network_interface_id'] : null,
        );
    }

    /**
     * @throws MigrationRefusedException
     */
    public function store(MigrateServerRequest $request, Server $server): DeploymentData
    {
        $this->migration->assertMovable($server);

        $target = Node::findOrFail($request->validated('node_id'));

        $deployment = $this->action->execute(
            $server,
            $target,
            (bool) $request->validated('acknowledge_address_change', false),
            MigrationTransport::tryFrom((string) $request->validated('transport', '')),
            $request->validated('storage_id'),
            $request->validated('network_interface_id'),
        );

        $this->queue->forget($server);

        Audit::record(
            AuditEvent::ADMIN_SERVER_MIGRATED,
            subject: $server,
            properties: [
                'from' => $server->node->name,
                'to' => $target->name,
                'vmid' => $server->vmid,
            ],
        );

        return DeploymentData::from($deployment->load('steps'))->include('steps');
    }

    /**
     * Undo a running migration. The server goes back to where it was, which
     * takes the jobs a moment.
     */
    public function cancel(Server $server): Response
    {
        $this->cancellation->cancel($server);

        Audit::record(
            AuditEvent::ADMIN_SERVER_MIGRATION_CANCELED,
            subject: $server,
            properties: ['node' => $server->node->name],
        );

        return response()->noContent();
    }

    /**
     * Try the steps a failed migration has left again. The server is on its
     * new node by then.
     */
    public function resume(Server $server): DeploymentData
    {
        $deployment = $this->unfinished->resume($server);

        Audit::record(
            AuditEvent::ADMIN_SERVER_MIGRATION_RESUMED,
            subject: $server,
            properties: ['node' => $server->node->name],
        );

        return DeploymentData::from($deployment->load('steps'))->include('steps');
    }

    /**
     * Clear a failed migration an admin has dealt with, which takes the server
     * out of the failed ones. One whose VM still has the network of its old
     * node can't be started either way.
     */
    public function dismissFailure(Server $server): Response
    {
        if ($server->lifecycle !== ServerLifecycle::MIGRATION_FAILED) {
            throw RefusedException::conflict('no_failed_migration', __('This server has no failed migration to dismiss.'));
        }

        // Convoy still has it on the node it left, where its VM no longer is.
        if (UnfinishedMigrationService::isSwitchPending($server)) {
            throw RefusedException::conflict('migration_unfinished', __("This server's VM is on its new node already. Try the remaining steps of the migration again instead."));
        }

        $server->update(['lifecycle' => ServerLifecycle::READY]);

        return response()->noContent();
    }
}
