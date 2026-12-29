<?php

namespace App\Services\Anchor;

use App\Data\Server\ConsoleSessionData;
use App\Enums\Anchor\AnchorCompatibility;
use App\Enums\Server\ConsoleType;
use App\Exceptions\Http\RefusedException;
use App\Models\Node;
use App\Models\Relay;
use App\Models\Server;
use App\Models\SystemActor;
use App\Models\User;
use App\Services\Api\JWTService;
use App\Services\Servers\GuestIdentityGuard;
use App\Settings\AnchorSettings;
use App\Support\Anchor\AnchorConsoleProtocol;
use App\Support\Anchor\AnchorProtocol;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

class AnchorSessionService
{
    public function __construct(
        private JWTService $jwt,
        private AnchorLivenessService $liveness,
        private AnchorSettings $settings,
        private GuestIdentityGuard $guests,
    ) {}

    /**
     * @param  ?string  $sessionId  the web session asking, so signing out can close the console
     */
    public function create(
        Server $server,
        User|SystemActor $user,
        ConsoleType $type,
        ?string $sessionId = null,
    ): ConsoleSessionData {
        // The node *is* the agent now, so there is no link to be missing --
        // only an agent that was never installed on it, which is the v4 shape
        // and stays a supported one.
        $agent = $server->node;

        if (! $agent->hasAnchor()) {
            throw RefusedException::conflict('anchor_not_installed', __("This server's node does not have an Anchor agent installed."));
        }

        $agent->loadMissing('relay');
        $this->ensureCompatible($agent);
        $password = $type === ConsoleType::NOVNC ? Str::random(8) : null;
        $console = [
            'type' => $type === ConsoleType::NOVNC ? 'qemu_vnc' : 'qemu_terminal',
            'vm_id' => $server->vmid,
            ...($password !== null ? ['password' => $password] : []),
        ];
        $expiresAt = CarbonImmutable::now()->addMinute();
        $agentToken = $this->issue(
            anchor: $agent,
            server: $server,
            user: $user,
            console: $console,
            expiresAt: $expiresAt,
            session: $sessionId === null ? null : AnchorConsoleProtocol::sessionClaim($sessionId),
        );

        $relay = $this->relayFor($agent);

        if ($relay !== null) {
            $this->ensureCompatible($relay);
            $ca = $agent->agentTrustedCa();

            // A relay that ignores `ca` checks the agent against public roots,
            // which a Proxmox certificate never chains to. Saying so here beats
            // a console that opens and closes without a word.
            if ($ca !== null && $agent->anchorCan(AnchorProtocol::TLS_CAPABILITY)
                && ! $relay->anchorCan(AnchorProtocol::RELAY_CA_CAPABILITY)) {
                throw RefusedException::conflict(
                    'relay_outdated',
                    __("Relay :anchor_name is too old to reach this node's agent. Update Anchor on the relay.", ['anchor_name' => $relay->anchorName()]),
                )->forCustomers($this->unavailable());
            }

            $token = $this->issue(
                anchor: $relay,
                server: $server,
                user: $user,
                console: $console,
                expiresAt: $expiresAt,
                relay: array_filter([
                    'url' => $this->websocketUrl($agent),
                    'token' => $agentToken,
                    'ca' => $ca,
                ], fn (?string $value): bool => $value !== null),
            );
            $endpoint = $relay;
        } else {
            $token = $agentToken;
            $endpoint = $agent;
        }

        // The session opens the screen of whatever VM has the server's VMID. Asked last, so that
        // what is wrong with the agent or the relay is said by the checks above.
        $this->guests->ensureOwn($server);

        return new ConsoleSessionData(
            url: $this->websocketUrl($endpoint),
            token: $token,
            protocol: AnchorProtocol::VERSION,
            type: $type,
            password: $password,
        );
    }

    /**
     * The relay a console for this node goes through: its own, else the
     * panel-wide default. Null means the browser connects to the agent.
     */
    public function relayFor(Node $agent): ?Relay
    {
        $agent->loadMissing('relay');

        return $agent->relay ?? $this->settings->defaultRelay();
    }

    /** @param array<string, mixed> $console @param array<string, string>|null $relay */
    private function issue(
        Node|Relay $anchor,
        Server $server,
        User|SystemActor $user,
        array $console,
        CarbonImmutable $expiresAt,
        ?array $relay = null,
        ?string $session = null,
    ): string {
        // An application token's console belongs to no person, so it is issued to the panel.
        $subject = $user instanceof User ? $user->uuid : 'system';

        return $this->jwt->issue(
            signingKey: $anchor->anchorSecret(),
            audience: $anchor->anchorUuid(),
            identifier: $subject.$server->uuid.$anchor->anchorUuid().Str::random(),
            claims: array_filter([
                'protocol' => AnchorProtocol::VERSION,
                'console' => $console,
                'relay' => $relay,
                'session' => $session,
            ], fn (mixed $value): bool => $value !== null),
            expiresAt: $expiresAt,
            subject: $subject,
        )->toString();
    }

    /**
     * An enrolled node gets an address at enrollment and a relay is created
     * with one, so this rarely fires. It exists because "rarely" is not a
     * type, and a console that declines with a sentence beats one that dies on
     * a null deep inside token issuance.
     */
    private function websocketUrl(Node|Relay $anchor): string
    {
        return $anchor->anchorWebsocketUrl() ?? throw RefusedException::conflict(
            'anchor_address_missing',
            __('Anchor :anchor_name has no address for the panel to reach it on.', ['anchor_name' => $anchor->anchorName()]),
        )->forCustomers($this->unavailable());
    }

    private function ensureCompatible(Node|Relay $anchor): void
    {
        $compatibility = $anchor->anchorCompatibility();

        // A stale heartbeat does not prove the Anchor is down — it may just be
        // unable to reach us. Before refusing the session, try reaching it the
        // other way round; a successful probe records a heartbeat of its own,
        // so the verdict has to be recomputed from the refreshed model rather
        // than reused from above.
        if ($compatibility === AnchorCompatibility::OFFLINE) {
            $this->liveness->refresh($anchor);
            $compatibility = $anchor->anchorCompatibility();
        }

        if ($compatibility !== AnchorCompatibility::COMPATIBLE) {
            throw RefusedException::conflict(
                'anchor_unavailable',
                __('Anchor :anchor_name is not online with a compatible protocol version.', ['anchor_name' => $anchor->anchorName()]),
            )->forCustomers($this->unavailable());
        }
    }

    /** A customer can't do anything about an Anchor, and isn't told the names of nodes and relays. */
    private function unavailable(): string
    {
        return __("The console isn't available right now. Try again later.");
    }
}
