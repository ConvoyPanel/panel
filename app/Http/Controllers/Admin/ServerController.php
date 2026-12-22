<?php

namespace App\Http\Controllers\Admin;

use App\Data\PaginationMeta;
use App\Data\Server\ServerData;
use App\Enums\Audit\AuditEvent;
use App\Enums\Server\PowerCommand;
use App\Enums\Server\ServerLifecycle;
use App\Enums\Server\SuspensionAction;
use App\Exceptions\Http\Server\ServerUnavailableException;
use App\Exceptions\Proxmox\RequestException;
use App\Facades\Audit;
use App\Http\Requests\Admin\Servers\Settings\UpdateBuildRequest;
use App\Http\Requests\Admin\Servers\Settings\UpdateGeneralInfoRequest;
use App\Http\Requests\Admin\Servers\StoreServerRequest;
use App\Http\Requests\Servers\SendPowerCommandRequest;
use App\Models\Filters\FiltersExactTyped;
use App\Models\Filters\FiltersServerWildcard;
use App\Models\Server;
use App\Models\User;
use App\Services\Proxmox\Server\ProxmoxServerClient;
use App\Services\Servers\CloudinitService;
use App\Services\Servers\Power\ServerPowerLockService;
use App\Services\Servers\SendServerPowerCommand;
use App\Services\Servers\ServerCreationService;
use App\Services\Servers\ServerDeletionService;
use App\Services\Servers\ServerNetworkService;
use App\Services\Servers\ServerOwnershipService;
use App\Services\Servers\ServerSuspensionService;
use App\Services\Servers\VmSyncService;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

class ServerController
{
    public function __construct(
        private ConnectionInterface $connection,
        private ServerDeletionService $deletionService,
        private ServerNetworkService $networkService,
        private ServerSuspensionService $suspensionService,
        private ServerCreationService $creationService,
        private CloudinitService $cloudinitService,
        private VmSyncService $buildModificationService,
        private ProxmoxServerClient $serverClient,
        private SendServerPowerCommand $powerCommand,
        private ServerPowerLockService $powerLock,
        private ServerOwnershipService $ownership,
    ) {}

    public function index(Request $request)
    {
        $servers = QueryBuilder::for(Server::query())
            ->with(['addresses', 'user', 'node', 'imageDefinition.group'])
            ->defaultSort('-id')
            ->allowedFilters(
                [
                    AllowedFilter::custom('*', new FiltersServerWildcard),
                    AllowedFilter::custom('node_id', FiltersExactTyped::bigint()),
                    AllowedFilter::custom('user_id', FiltersExactTyped::bigint()),
                    AllowedFilter::exact('external_id'),
                    'name',
                    'hostname',
                    /*
                     * The admin dashboard's "Needs attention" links land here. Each token
                     * matches the query that dashboard count uses, and several tokens OR
                     * together like any other faceted filter.
                     */
                    AllowedFilter::callback('status', function (Builder $query, $value): void {
                        $tokens = array_filter(
                            (array) $value,
                            fn ($token) => $token !== null && $token !== '',
                        );

                        if ($tokens === []) {
                            return;
                        }

                        $query->where(function (Builder $outer) use ($tokens): void {
                            foreach ($tokens as $token) {
                                $outer->orWhere(function (Builder $inner) use ($token): void {
                                    match ($token) {
                                        'failed' => $inner->whereIn('lifecycle', ServerLifecycle::failed()),
                                        'flagged' => $inner->whereNotNull('flagged_at'),
                                        'suspended' => $inner->whereNotNull('suspended_at'),
                                        // An unknown token matches nothing rather than widening the list.
                                        default => $inner->whereRaw('1 = 0'),
                                    };
                                });
                            }
                        });
                    }),
                ],
            )
            ->paginate(min($request->query('per_page', 50), 100))->appends(
                $request->query(),
            );

        return PaginationMeta::paginate($servers, ServerData::class);
    }

    public function show(Request $request, Server $server)
    {
        $server->load(['node', 'imageDefinition.group']);

        return ServerData::from($server);
    }

    public function store(StoreServerRequest $request)
    {
        $server = $this->creationService->handle($request->validated());

        $server->load(['addresses', 'user', 'node']);

        Audit::record(
            AuditEvent::ADMIN_SERVER_CREATED,
            subject: $server,
            properties: ['name' => $server->name, 'node' => $server->node->name],
        );

        return ServerData::from($server);
    }

    public function update(UpdateGeneralInfoRequest $request, Server $server)
    {
        $this->connection->transaction(function () use ($request, $server) {
            if ($request->hostname !== $server->hostname && ! empty($request->hostname)) {
                try {
                    $this->cloudinitService->setHostname($server, $request->hostname);
                } catch (RequestException) {
                    throw new ServiceUnavailableHttpException(
                        message: "Server {$server->uuid} failed to sync hostname.",
                    );
                }
            }

            $server->update($request->safe()->except('user_id'));

            // Read now: the owner change below saves the server again, and getChanges() only
            // remembers the last save.
            $changed = $server->getChangedAttributeNames();

            $ownerChanged = $request->has('user_id') && $this->ownership->transfer(
                $server,
                User::query()->findOrFail($request->validated('user_id')),
            );

            // The owner change records its own, admin-only entry, so a request that only changed
            // the owner needs no second one here.
            if ($changed !== [] || ! $ownerChanged) {
                Audit::record(
                    AuditEvent::ADMIN_SERVER_UPDATED,
                    subject: $server,
                    properties: ['changed' => $changed],
                );
            }
        });

        $server->load(['addresses', 'user', 'node']);

        return ServerData::from($server);
    }

    public function updateBuild(UpdateBuildRequest $request, Server $server)
    {
        $server->update($request->safe()->except('address_ids'));

        // Read now: the build below can save the server again (it stamps a missing
        // smbios_uuid), and getChanges() only remembers the last save.
        $changed = $server->getChangedAttributeNames();

        // The primary disk row mirrors the column; the disks list reads the row.
        if (in_array('disk', $changed, true)) {
            $server->primaryDisk()->update(['size' => $server->disk]);
        }

        // Build/limit-only forms must not have to echo the server's addresses
        // back merely to preserve them. Only reconcile IP assignments when a
        // caller explicitly includes that part of the payload.
        if ($request->has('address_ids')) {
            $this->networkService->syncAddresses($server, $request->address_ids ?? []);
        }

        try {
            $this->buildModificationService->handle($server);
        } catch (RequestException $e) {
            // do nothing
        }

        // Resource limits are what a customer is billed on, so a change here belongs in their
        // server's feed as well as the admin log.
        Audit::record(
            AuditEvent::ADMIN_SERVER_BUILD_UPDATED,
            subject: $server,
            properties: ['changed' => $changed],
        );

        $server->load(['addresses', 'user', 'node']);

        return ServerData::from($server);
    }

    public function suspend(Server $server)
    {
        $this->suspensionService->toggle($server);

        Audit::record(AuditEvent::ADMIN_SERVER_SUSPENDED, subject: $server);

        return response()->noContent();
    }

    public function unsuspend(Server $server)
    {
        $this->refuseWhileMigrating($server, 'unsuspending it');

        $this->suspensionService->toggle($server, SuspensionAction::UNSUSPEND);

        Audit::record(AuditEvent::ADMIN_SERVER_UNSUSPENDED, subject: $server);

        return response()->noContent();
    }

    public function getState(Server $server)
    {
        $state = $this->serverClient->setServer($server)->getState();
        $state->pendingPowerAction = $this->powerLock->resolve($server);
        $state->lastPowerAction = $this->powerLock->result($server);

        return $state;
    }

    public function sendPowerCommand(SendPowerCommandRequest $request, Server $server)
    {
        $this->refuseWhileMigrating($server, 'changing its power state');

        $command = $request->enum('command', PowerCommand::class);

        $this->powerCommand->handle($server, $command);

        // A separate event from the client-side one: "staff power-cycled your server" and "you
        // power-cycled your server" read very differently in the owner's feed.
        Audit::record(
            AuditEvent::ADMIN_SERVER_POWER_SENT,
            subject: $server,
            properties: ['command' => $command->value],
        );

        return response()->noContent();
    }

    public function destroy(Request $request, Server $server)
    {
        $this->connection->transaction(function () use ($server, $request) {
            // A failed deletion can be run again; one still running can't. The row is locked so
            // two requests can't both start one.
            $locked = Server::query()->lockForUpdate()->findOrFail($server->id);

            if ($locked->lifecycle === ServerLifecycle::DELETING) {
                throw new ServerUnavailableException($server);
            }

            // Its queued steps would go on without the server they are moving, and leave the
            // guest behind on one node or both.
            $this->refuseWhileMigrating($locked, 'deleting it');

            $server->update(['lifecycle' => ServerLifecycle::DELETING->value]);

            $properties = [
                'name' => $server->name,
                'uuid' => $server->uuid,
                'no_purge' => (bool) $request->input('no_purge', false),
            ];

            $this->deletionService->handle($server, $request->input('no_purge', false));

            // Retained forever: "who deleted this server" is one of the questions an audit log
            // exists to answer, and the subject morph will not resolve once the row is gone.
            Audit::record(
                AuditEvent::ADMIN_SERVER_DELETED,
                subject: $server,
                properties: $properties,
            );
        });

        return response()->noContent();
    }

    /**
     * A migration stops the guest, copies it and starts the copy. Anything that starts, stops
     * or removes the guest in between works against it.
     */
    private function refuseWhileMigrating(Server $server, string $action): void
    {
        if ($server->lifecycle === ServerLifecycle::MIGRATING) {
            throw new ConflictHttpException("This server is being migrated. Wait for the migration to finish before {$action}.");
        }
    }
}
