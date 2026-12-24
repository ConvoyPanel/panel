<?php

namespace App\Http\Controllers\Client\Servers;

use App\Data\Server\Deployments\DeploymentData;
use App\Data\Server\ServerData;
use App\Enums\Audit\AuditEvent;
use App\Enums\Server\ConsoleType;
use App\Enums\Server\DeploymentStatus;
use App\Enums\Server\PowerCommand;
use App\Enums\Server\ServerLifecycle;
use App\Facades\Audit;
use App\Http\Requests\Client\Servers\CreateConsoleSessionRequest;
use App\Http\Requests\Client\Servers\RetryInstallationRequest;
use App\Http\Requests\Servers\SendPowerCommandRequest;
use App\Models\Filters\FiltersServerWildcard;
use App\Models\Server;
use App\Models\Sorts\SortsByExpression;
use App\Services\Anchor\AnchorSessionService;
use App\Services\Proxmox\Server\ProxmoxServerClient;
use App\Services\Servers\GuestIdentityService;
use App\Services\Servers\Power\ServerPowerLockService;
use App\Services\Servers\SendServerPowerCommand;
use App\Support\Api\QueryBuilder;
use App\Support\PerPage;
use Illuminate\Http\Request;
use Spatie\QueryBuilder\AllowedFilter;

class ServerController
{
    public function __construct(
        private AnchorSessionService $anchorSession,
        private ProxmoxServerClient $serverClient,
        private SendServerPowerCommand $powerCommand,
        private ServerPowerLockService $powerLock,
        private GuestIdentityService $identity,
    ) {}

    public function index(Request $request)
    {
        $search = new FiltersServerWildcard(isStaff: false);

        $servers = QueryBuilder::for(Server::query()->ownedBy($request->user()))
            // The list shows each server's OS logo, the address it answers on, and what its node can do.
            ->with([
                'node' => fn ($query) => $query->forList(),
                'imageDefinition.group',
                'addresses',
                'networkInterface',
                'portForwards',
            ])
            ->allowedFilters(['name', AllowedFilter::custom('*', $search)])
            ->defaultSort('id')
            ->allowedSorts([
                'id',
                SortsByExpression::text('name', 'servers.name'),
                SortsByExpression::text('hostname', 'servers.hostname'),
            ])
            ->paginate(PerPage::from($request))
            ->appends($request->query());

        return $search->paginate($servers, $request);
    }

    public function show(Server $server)
    {
        // The sidebar shows the server's OS logo.
        $server->load('imageDefinition.group');
        // Where it's reached, under its name on a phone.
        $server->load(['addresses', 'networkInterface', 'portForwards']);

        return ServerData::from($server);
    }

    public function getDeployment(Server $server)
    {
        $query = $server->deployments()->latest('requested_at');

        if ($server->lifecycle === ServerLifecycle::INSTALL_FAILED) {
            $query->where('status', DeploymentStatus::FAILED);
        }

        // Deliberately no `nonCompleted()` filter on the running branch. A
        // deployment's terminal status and the server lifecycle it implies are
        // written in one transaction (ManagesDeploymentLifecycle::onComplete),
        // so scoping this to in-flight deployments meant the completed one was
        // never servable: the last poll before the commit still showed a step
        // running, and every poll after it 204'd. The progress screen could
        // therefore never show the finish — the one moment worth watching — and
        // instead emptied itself out while it waited to be replaced. The only
        // caller is that screen, and it renders solely for a server whose
        // lifecycle is transient, so "the latest deployment" is what it wants.

        // `template` was the relation this used to carry; the definition it points at is
        // `imageDefinition` since templates became images, and the payload exposes it as
        // `image`. Eager-loading a relation that no longer exists throws, so every call to
        // this endpoint failed -- the progress screen is its only caller and nothing covered it.
        $deployment = $query->with(['imageDefinition', 'steps'])->first();

        if (! $deployment) {
            return response()->noContent();
        }

        return DeploymentData::from($deployment)->include('image', 'steps');
    }

    public function retryInstallation(RetryInstallationRequest $request, Server $server)
    {
        $server->update([
            'lifecycle' => ServerLifecycle::DEFERRED_OS_SELECTION,
        ]);

        Audit::record(AuditEvent::SERVER_INSTALLATION_RETRIED, subject: $server);

        return response()->noContent();
    }

    public function getState(Server $server)
    {
        $state = $this->serverClient->setServer($server)->getState();
        $state->pendingPowerAction = $this->powerLock->resolve($server, $state);
        $state->lastPowerAction = $this->powerLock->result($server);

        return $state;
    }

    public function sendPowerCommand(Server $server, SendPowerCommandRequest $request)
    {
        $command = $request->enum('command', PowerCommand::class);

        $this->powerCommand->handle($server, $command);

        // Records the request, not the outcome: the command is dispatched asynchronously. The
        // entry is marked later if its task fails. See docs/audit-log-plan.md.
        $this->powerLock->attachEntry($server, Audit::record(
            AuditEvent::SERVER_POWER_SENT,
            subject: $server,
            properties: ['command' => $command->value],
        ));

        return response()->noContent();
    }

    public function createConsoleSession(CreateConsoleSessionRequest $request, Server $server)
    {
        // The node is the agent now; only the relay it routes through is a
        // separate record to load.
        $server->node->loadMissing('relay');

        $type = $request->enum('type', ConsoleType::class);

        $session = $this->anchorSession->create(
            server: $server,
            user: $request->user(),
            type: $type,
            sessionId: $request->hasSession() ? $request->session()->getId() : null,
        );

        // The session opens the screen of whatever VM has the server's VMID. Asked last, so that
        // what is wrong with the node's agent is said by the checks above.
        $this->identity->assertNotReplaced($server);

        // Console access is the one client action that hands out an interactive shell, so it is
        // worth a line in the log even though it changes nothing.
        Audit::record(
            AuditEvent::SERVER_CONSOLE_SESSION_CREATED,
            subject: $server,
            properties: ['type' => $type->value],
        );

        return $session;
    }
}
