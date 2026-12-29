<?php

namespace App\Services\Servers;

use App\Actions\Server\MigrateServerAction;
use App\Enums\Audit\AuditEvent;
use App\Enums\Server\DeploymentStatus;
use App\Enums\Server\DeploymentType;
use App\Exceptions\Http\Node\NodeChangesPausedException;
use App\Exceptions\Http\RefusedException;
use App\Exceptions\Proxmox\AgentUnavailableException;
use App\Exceptions\Service\Server\MigrationRefusedException;
use App\Exceptions\Service\Server\ServerFlaggedException;
use App\Facades\Audit;
use App\Jobs\Server\StartQueuedMigrationsJob;
use App\Models\Node;
use App\Models\QueuedMigration;
use App\Models\Server;
use App\Models\SystemActor;
use App\Models\User;
use App\Services\Nodes\NodeReachability;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Moves several servers to one node, one after another.
 *
 * Copying them all at once would fill the link and the disks of both nodes, and
 * keep every one of them off for as long as the whole lot takes. The next one
 * starts when the one before it is over, whether that worked or not, so nobody
 * has to keep a page open for it.
 *
 * Whether a server can move is decided at its turn, with what is true then. One
 * that can't is a failed migration with the reason, like one that was started
 * by hand, and the ones behind it go on.
 */
class MigrationQueueService
{
    public function __construct(
        private MigrateServerAction $action,
        private ServerMigrationService $migration,
        private NodeReachability $answering,
    ) {}

    /**
     * Put servers at the end of a queue of their own. One that already waits
     * somewhere else leaves that queue.
     *
     * @param  Collection<int, Server>  $servers  in the order they move
     */
    public function add(
        Collection $servers,
        Node $target,
        ?int $storageId,
        ?int $interfaceId,
        bool $acknowledged,
        ?User $requester,
    ): void {
        DB::transaction(function () use ($servers, $target, $storageId, $interfaceId, $acknowledged, $requester): void {
            QueuedMigration::query()->waiting()->whereIn('server_id', $servers->pluck('id'))->delete();

            $batch = (string) Str::uuid();

            foreach ($servers as $server) {
                QueuedMigration::create([
                    'batch' => $batch,
                    'server_id' => $server->id,
                    'node_id' => $target->id,
                    'storage_id' => $storageId,
                    'network_interface_id' => $interfaceId,
                    'acknowledges_address_change' => $acknowledged,
                    'requested_by' => $requester?->id,
                ]);
            }
        });

        foreach ($servers as $server) {
            Audit::record(AuditEvent::ADMIN_SERVER_MIGRATION_QUEUED, $server, [
                'from' => $server->node->name,
                'to' => $target->name,
            ]);
        }

        StartQueuedMigrationsJob::dispatch();
    }

    /**
     * Take servers out of the queue. One that is already moving isn't touched.
     *
     * @param  list<string>  $uuids
     */
    public function remove(array $uuids): void
    {
        QueuedMigration::query()
            ->waiting()
            ->whereHas('server', fn ($query) => $query->whereIn('uuid', $uuids))
            ->with(['server', 'node'])
            ->get()
            ->each(function (QueuedMigration $queued): void {
                $queued->delete();

                Audit::record(AuditEvent::ADMIN_SERVER_MIGRATION_CANCELED, $queued->server, ['node' => $queued->node->name]);
            });
    }

    /** For a server an admin moves by hand, which then has no turn to wait for. */
    public function forget(Server $server): void
    {
        QueuedMigration::query()->waiting()->where('server_id', $server->id)->delete();
    }

    /** Start the next server of every queue that isn't moving one. */
    public function advance(): void
    {
        QueuedMigration::query()
            ->whereHas('deployment', fn ($query) => $query->whereNotIn('status', [DeploymentStatus::PENDING, DeploymentStatus::RUNNING]))
            ->delete();

        $moving = QueuedMigration::query()->whereNotNull('deployment_id')->pluck('batch');

        QueuedMigration::query()
            ->waiting()
            ->whereNotIn('batch', $moving)
            ->with(['server.node', 'node', 'requester'])
            ->orderBy('id')
            ->get()
            ->groupBy('batch')
            ->each(fn (Collection $queue) => $queue->first(fn (QueuedMigration $queued) => $this->start($queued)));
    }

    /** Whether the server is moving now. */
    private function start(QueuedMigration $queued): bool
    {
        $server = $queued->server;

        if ($server->node_id === $queued->node_id) {
            $queued->delete();

            return false;
        }

        // These pass, and the server gets its turn when they have.
        if ($server->lifecycle->isBusy()
            || $server->disks()->whereNotNull('moving_to_storage_id')->exists()
            || $this->isAway($server->node)
            || $this->isAway($queued->node)) {
            return false;
        }

        try {
            $this->migration->assertMovable($server);

            $deployment = $this->action->execute(
                $server,
                $queued->node,
                $queued->acknowledges_address_change,
                storageId: $queued->storage_id,
                interfaceId: $queued->network_interface_id,
            );
        } catch (NodeChangesPausedException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            // A node that just went away, which counts as down after the next
            // try, or something that was started on the server meanwhile.
            $isPassing = $exception instanceof ConnectionException && ! $exception instanceof AgentUnavailableException
                || $exception instanceof RefusedException && in_array($exception->errorCode(), ['server_busy', 'disk_being_moved'], true);

            if (! $isPassing) {
                report($exception);
                $this->refuse($queued, $exception);
            }

            return false;
        }

        $queued->update(['deployment_id' => $deployment->id]);

        Audit::record(
            AuditEvent::ADMIN_SERVER_MIGRATED,
            $server,
            ['from' => $server->node->name, 'to' => $queued->node->name, 'vmid' => $server->vmid],
            $queued->requester ?? SystemActor::instance(),
        );

        return true;
    }

    private function isAway(Node $node): bool
    {
        return $this->answering->isDown($node) || $node->has_quorum === false;
    }

    private function refuse(QueuedMigration $queued, Throwable $exception): void
    {
        DB::transaction(function () use ($queued, $exception): void {
            // The move may have got as far as a deployment of its own.
            $deployment = $queued->server->deployments()
                ->where('type', DeploymentType::MIGRATE)
                ->where('requested_at', '>=', $queued->created_at)
                ->latest('id')
                ->first();

            if ($deployment === null) {
                $deployment = $queued->server->deployments()->create([
                    'type' => DeploymentType::MIGRATE,
                    'status' => DeploymentStatus::PENDING,
                    'should_start_on_completion' => false,
                    'requested_at' => now(),
                ]);
                $deployment->addSteps([['name' => 'migrate-vm', 'status' => DeploymentStatus::PENDING]])
                    ->first()
                    ->markFailed($exception instanceof RefusedException || $exception instanceof ServerFlaggedException
                        ? new MigrationRefusedException($exception->getMessage())
                        : $exception);
                $deployment->fail();
            }

            $queued->delete();
        });
    }
}
