<?php

namespace App\Http\Controllers\Admin;

use App\Data\Server\ServerData;
use App\Enums\Audit\AuditEvent;
use App\Enums\Server\PowerCommand;
use App\Enums\Server\ServerFlagReason;
use App\Enums\Server\ServerLifecycle;
use App\Enums\Server\SuspensionAction;
use App\Exceptions\Http\RefusedException;
use App\Exceptions\Http\Server\ServerUnavailableException;
use App\Exceptions\Proxmox\RequestException;
use App\Facades\Audit;
use App\Http\Requests\Admin\Servers\Settings\UpdateBuildRequest;
use App\Http\Requests\Admin\Servers\Settings\UpdateGeneralInfoRequest;
use App\Http\Requests\Admin\Servers\StoreServerRequest;
use App\Http\Requests\Admin\Servers\SuspendServerRequest;
use App\Http\Requests\Servers\SendPowerCommandRequest;
use App\Models\Filters\FiltersExactText;
use App\Models\Filters\FiltersExactTyped;
use App\Models\Filters\FiltersServerWildcard;
use App\Models\Filters\SearchTerm;
use App\Models\Server;
use App\Models\Sorts\SortsByExpression;
use App\Models\User;
use App\Notifications\ServerSuspended;
use App\Services\Mail\MailConfigurator;
use App\Services\Proxmox\Server\ProxmoxServerClient;
use App\Services\Servers\CloudinitService;
use App\Services\Servers\GuestIdentityService;
use App\Services\Servers\Power\ServerPowerLockService;
use App\Services\Servers\SendServerPowerCommand;
use App\Services\Servers\ServerBuildUpdateService;
use App\Services\Servers\ServerCreationService;
use App\Services\Servers\ServerDeletionService;
use App\Services\Servers\ServerOwnershipService;
use App\Services\Servers\ServerSuspensionService;
use App\Services\Servers\ServerTagService;
use App\Support\Api\QueryBuilder;
use App\Support\PerPage;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Spatie\QueryBuilder\AllowedFilter;

class ServerController
{
    public function __construct(
        private ConnectionInterface $connection,
        private ServerDeletionService $deletionService,
        private ServerSuspensionService $suspensionService,
        private ServerCreationService $creationService,
        private CloudinitService $cloudinitService,
        private ServerBuildUpdateService $buildUpdateService,
        private ProxmoxServerClient $serverClient,
        private SendServerPowerCommand $powerCommand,
        private ServerPowerLockService $powerLock,
        private ServerOwnershipService $ownership,
        private ServerTagService $tags,
        private GuestIdentityService $identity,
    ) {}

    public function index(Request $request)
    {
        $search = new FiltersServerWildcard;

        $servers = QueryBuilder::for(Server::query())
            ->with(['addresses', 'networkInterface', 'portForwards', 'user', 'node', 'imageDefinition.group', 'queuedMigration.node'])
            ->defaultSort('-id')
            // Named after the table's column ids, which is what it sends when a header is clicked.
            ->allowedSorts([
                'id',
                SortsByExpression::text('name', 'servers.name'),
                SortsByExpression::text('hostname', 'servers.hostname'),
                SortsByExpression::text('owner', '(select name from users where users.id = servers.user_id)'),
                SortsByExpression::text('node', '(select display_name from nodes where nodes.id = servers.node_id)'),
                SortsByExpression::named('created_at', 'servers.created_at'),
            ])
            ->allowedFilters(
                [
                    AllowedFilter::custom('*', $search),
                    AllowedFilter::custom('node_id', FiltersExactTyped::bigint()),
                    AllowedFilter::custom('user_id', FiltersExactTyped::bigint()),
                    AllowedFilter::custom('external_id', new FiltersExactText),
                    'name',
                    'hostname',
                    // Servers carrying every tag given: `filter[tags]=nomail,managed`.
                    AllowedFilter::callback('tags', function (Builder $query, $value): void {
                        foreach ((array) $value as $tag) {
                            $query->whereJsonContains('tags', Str::lower(SearchTerm::from($tag)));
                        }
                    }),
                    /*
                     * The admin dashboard's numbers and its "Needs attention" links land
                     * here. Each token matches the query that dashboard count uses, and
                     * several tokens OR together like any other faceted filter.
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
                                        'ready' => $inner->where('lifecycle', ServerLifecycle::READY)->whereNull('suspended_at'),
                                        'waiting' => $inner->where('lifecycle', ServerLifecycle::DEFERRED_OS_SELECTION),
                                        'restoring' => $inner->where('lifecycle', ServerLifecycle::RESTORING_BACKUP),
                                        'installing', 'deleting' => $inner->where('lifecycle', $token),
                                        'migrating' => $inner->where('lifecycle', $token)->orWhereHas('queuedMigration'),
                                        // An unknown token matches nothing rather than widening the list.
                                        default => $inner->whereRaw('1 = 0'),
                                    };
                                });
                            }
                        });
                    }),
                ],
            )
            ->paginate(PerPage::from($request))->appends(
                $request->query(),
            );

        return $search->paginate($servers, $request);
    }

    public function show(Request $request, Server $server)
    {
        $server->load(['node', 'imageDefinition.group', 'queuedMigration.node', 'suspendedBy', 'disks']);
        // Where it's reached and whose it is, under its name on a phone.
        $server->load(['addresses', 'networkInterface', 'portForwards', 'user']);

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
            // Without a guest there is nowhere to write it. The install does.
            if ($request->hostname !== $server->hostname && ! empty($request->hostname) && $server->hasGuest()) {
                try {
                    $this->cloudinitService->setHostname($server, $request->hostname);
                } catch (RequestException) {
                    throw RefusedException::unavailable(
                        'hostname_not_saved',
                        __("The hostname couldn't be saved on the server's node. Nothing was changed. Try again."),
                    );
                }
            }

            $server->update($request->safe()->except(['user_id', 'tags']));

            // Read now: the owner change below saves the server again, and getChanges() only
            // remembers the last save.
            $changed = $server->getChangedAttributeNames();

            $ownerChanged = $request->has('user_id') && $this->ownership->transfer(
                $server,
                User::query()->findOrFail($request->validated('user_id')),
            );

            $tagsChanged = $request->has('tags') && $this->tags->set($server, $request->validated('tags'));

            // The owner and the tags record their own, admin-only entries, so a request that only
            // changed those needs no second one here.
            if ($changed !== [] || (! $ownerChanged && ! $tagsChanged)) {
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
        // Build/limit-only forms must not have to echo the server's addresses
        // back merely to preserve them. Only reconcile IP assignments when a
        // caller explicitly includes that part of the payload.
        $changed = $this->buildUpdateService->handle(
            $server,
            $request->attributesForServer(),
            $request->has('limits.addresses') ? ($request->input('limits.addresses') ?? []) : null,
        );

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

    public function suspend(SuspendServerRequest $request, Server $server, MailConfigurator $mail)
    {
        $wasSuspended = $server->isSuspended();
        $reason = $request->validated('reason');
        $by = $request->user();

        $this->suspensionService->toggle(
            $server,
            reason: $reason,
            by: $by instanceof User ? $by : null,
        );

        Audit::record(
            AuditEvent::ADMIN_SERVER_SUSPENDED,
            subject: $server,
            properties: $reason === null ? [] : ['reason' => $reason],
        );

        // Not again for one that was already suspended: an integration may send this twice.
        if ($request->boolean('send_email') && ! $wasSuspended && $mail->isConfigured()) {
            $server->user->notify(new ServerSuspended($server, $reason));
        }

        return response()->noContent();
    }

    public function unsuspend(Server $server)
    {
        $this->refuseWhileMigrating($server, __('This server is being migrated. Wait for the migration to finish before unsuspending it.'));

        $this->suspensionService->toggle($server, SuspensionAction::UNSUSPEND);

        Audit::record(AuditEvent::ADMIN_SERVER_UNSUSPENDED, subject: $server);

        return response()->noContent();
    }

    public function getState(Server $server)
    {
        $this->identity->assertNotFlagged($server);

        $state = $this->serverClient->setServer($server)->getState();
        $state->pendingPowerAction = $this->powerLock->resolve($server, $state);
        $state->lastPowerAction = $this->powerLock->result($server)?->forViewer();

        return $state;
    }

    public function sendPowerCommand(SendPowerCommandRequest $request, Server $server)
    {
        $this->refuseWhileMigrating($server, __('This server is being migrated. Wait for the migration to finish before changing its power state.'));

        $command = $request->enum('command', PowerCommand::class);

        $this->powerCommand->handle($server, $command);

        // A separate event from the client-side one: "staff power-cycled your server" and "you
        // power-cycled your server" read very differently in the owner's feed.
        $this->powerLock->attachEntry($server, Audit::record(
            AuditEvent::ADMIN_SERVER_POWER_SENT,
            subject: $server,
            properties: ['command' => $command->value],
        ));

        return response()->noContent();
    }

    /** Takes the VM at the server's VMID as the server's, when Convoy didn't recognize it. */
    public function confirmGuest(Server $server)
    {
        if ($server->flag_reason !== ServerFlagReason::IDENTITY_MISMATCH) {
            throw RefusedException::conflict('guest_already_recognized', __("Convoy already recognizes this server's VM."));
        }

        $this->identity->accept($server);

        Audit::record(
            AuditEvent::ADMIN_SERVER_GUEST_CONFIRMED,
            subject: $server,
            properties: ['vmid' => $server->vmid, 'smbios_uuid' => $server->smbios_uuid],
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
            $this->refuseWhileMigrating($locked, __('This server is being migrated. Wait for the migration to finish before deleting it.'));

            $hasGuest = $locked->mayHaveGuest();

            $server->update(['lifecycle' => ServerLifecycle::DELETING->value]);

            $properties = [
                'name' => $server->name,
                'uuid' => $server->uuid,
                'no_purge' => (bool) $request->input('no_purge', false),
            ];

            $this->deletionService->handle($server, (bool) $request->input('no_purge', false), $hasGuest);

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
    private function refuseWhileMigrating(Server $server, string $message): void
    {
        if ($server->lifecycle === ServerLifecycle::MIGRATING) {
            throw RefusedException::conflict('server_migrating', $message);
        }
    }
}
