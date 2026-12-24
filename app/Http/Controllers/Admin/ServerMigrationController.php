<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Server\MigrateServerAction;
use App\Data\Server\Deployments\DeploymentData;
use App\Data\Server\Migration\MigrationPlanData;
use App\Data\Server\Migration\MigrationPreviewData;
use App\Enums\Audit\AuditEvent;
use App\Enums\Server\MigrationTransport;
use App\Enums\Server\ServerFlagReason;
use App\Enums\Server\ServerLifecycle;
use App\Exceptions\Http\RefusedException;
use App\Exceptions\Service\Server\MigrationRefusedException;
use App\Exceptions\Service\Server\ServerFlaggedException;
use App\Facades\Audit;
use App\Http\Requests\Admin\Servers\MigrateServerRequest;
use App\Models\Node;
use App\Models\Server;
use App\Services\Servers\MigrationCancellationService;
use App\Services\Servers\ServerMigrationService;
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
    ) {}

    /** Every other node, with the verdict for sending this server to it, per transport. */
    public function index(Server $server): MigrationPlanData
    {
        $this->refuseWhileBusy($server);

        return $this->migration->plan($server);
    }

    /**
     * One destination, down to the addresses it keeps, loses and gains.
     * `?transport=` picks the row of a member that has two. `?storage_id=` and
     * `?network_interface_id=` say where on it the server goes.
     */
    public function show(Request $request, Server $server, int $destination): MigrationPreviewData
    {
        $this->refuseWhileBusy($server);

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
        $this->refuseWhileBusy($server);

        $target = Node::findOrFail($request->validated('node_id'));

        $deployment = $this->action->execute(
            $server,
            $target,
            (bool) $request->validated('acknowledge_address_change', false),
            MigrationTransport::tryFrom((string) $request->validated('transport', '')),
            $request->validated('storage_id'),
            $request->validated('network_interface_id'),
        );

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
     * Clear a failed migration an admin has dealt with. The server is usable
     * either way; this takes it out of the failed servers.
     */
    public function dismissFailure(Server $server): Response
    {
        if ($server->lifecycle !== ServerLifecycle::MIGRATION_FAILED) {
            throw RefusedException::conflict('no_failed_migration', __('This server has no failed migration to dismiss.'));
        }

        $server->update(['lifecycle' => ServerLifecycle::READY]);

        return response()->noContent();
    }

    /**
     * An install, a restore or another migration owns the guest's config while
     * it runs. Stacking a migration on top of one is how two chains end up
     * writing the same rows in an order neither of them chose.
     *
     * A server whose placement is flagged is refused for a different reason:
     * every Proxmox URL a migration builds is derived from `node_id`. Moving a
     * guest from a node it may not be on is not a migration, it is a guess. A
     * flag about a copy left on another node doesn't stop it.
     */
    private function refuseWhileBusy(Server $server): void
    {
        if ($server->lifecycle->isBusy()) {
            throw RefusedException::conflict(
                'server_busy',
                __('This server is busy. Wait for the operation in progress to finish before migrating it.'),
            );
        }

        if (! $server->hasGuest()) {
            throw RefusedException::conflict(
                'server_without_os',
                __('This server has no operating system yet, so there is no VM to migrate. Install one first.'),
            );
        }

        // A restore that isn't finished still has disks and settings to put back on this node.
        if ($server->placementInDoubt() || $server->flag_reason === ServerFlagReason::RESTORE_INCOMPLETE) {
            throw new ServerFlaggedException($server);
        }

        if ($server->disks()->whereNotNull('moving_to_storage_id')->exists()) {
            throw RefusedException::conflict('disk_being_moved', __('A disk on this server is being moved. Wait for it to finish before migrating.'));
        }
    }
}
