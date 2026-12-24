<?php

namespace App\Http\Controllers\Anchor;

use App\Enums\Anchor\AnchorMode;
use App\Enums\Audit\AuditEvent;
use App\Enums\Node\ConnectionErrorCode;
use App\Facades\Audit;
use App\Http\Middleware\SignAnchorResponse;
use App\Http\Requests\Anchor\ConsumeEnrollmentRequest;
use App\Models\Node;
use App\Models\Relay;
use App\Services\Anchor\AgentAddressCheck;
use App\Services\Anchor\AgentAddressCheckService;
use App\Services\Anchor\AnchorEnrollmentKeyService;
use App\Services\Anchor\AnchorSelfRegistrationService;
use App\Services\Anchor\BundledRelayService;
use App\Services\Anchor\PanelIdentity;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

class EnrollmentController
{
    public function __construct(
        private AnchorSelfRegistrationService $selfRegistration,
        private BundledRelayService $bundledRelay,
        private AgentAddressCheckService $addressCheck,
        private PanelIdentity $identity,
    ) {}

    public function __invoke(ConsumeEnrollmentRequest $request)
    {
        $token = $request->string('token')->toString();

        /*
         * Which question is being asked is decided by the token's shape, not by
         * which lookup happens to find a row.
         *
         * Looking up both and taking whichever hits would mean a mistyped
         * rotation token falls through and gets evaluated as an attempt to
         * enroll a stranger -- the two paths have very different consequences,
         * so which one a request is on must not depend on a query missing.
         */
        if ($this->bundledRelay->matches($token) && $request->mode() !== AnchorMode::RELAY) {
            throw new UnprocessableEntityHttpException('This token enrolls the bundled relay. Run the enrollment with --mode relay.');
        }

        if ($this->bundledRelay->matches($token) && ! $this->bundledRelay->accepts($request)) {
            throw new UnprocessableEntityHttpException('This token works only inside the panel\'s own Docker network. To enroll a relay elsewhere, add one on the Relays page.');
        }

        [$installation, $check] = match (true) {
            $this->bundledRelay->matches($token) => [$this->enrollBundledRelay($request), null],
            Str::startsWith($token, AnchorEnrollmentKeyService::TOKEN_PREFIX) => $this->selfRegister($request, $token),
            default => $this->rotate($token, $request->proxmoxCa(), $request->report()),
        };

        return response()->json([
            'config' => $this->config($installation),
            'name' => $installation->anchorName(),
            // `anchor enroll` prints the result from this.
            'reachability' => $check?->toResponse(),
            // What Anchor writes to anchor.toml beside the key it pinned.
            'panel_identity' => $this->identity->document(SignAnchorResponse::signer($request)),
        ]);
    }

    private function enrollBundledRelay(ConsumeEnrollmentRequest $request): Relay
    {
        AnchorSelfRegistrationService::ensurePanelIdentity($request->report());

        return $this->bundledRelay->enroll($request->report());
    }

    /**
     * A host the panel has never seen, holding a valid enrollment key.
     *
     * @return array{0: Node, 1: AgentAddressCheck}
     */
    private function selfRegister(ConsumeEnrollmentRequest $request, string $token): array
    {
        ['node' => $node, 'check' => $check] = $this->selfRegistration->register(
            token: $token,
            mode: $request->mode(),
            report: $request->report(),
            ca: $request->proxmoxCa(),
        );

        /*
         * No actor: the enrolling machine is not a panel principal, and casting
         * it as one would put a host in the same column as the admins. "Who
         * let this in" is answered through the key named here, which leads to
         * the admin who cut it.
         */
        Audit::record(
            AuditEvent::ADMIN_ANCHOR_SELF_ENROLLED,
            subject: $node,
            properties: [
                'name' => $node->name,
                'mode' => AnchorMode::AGENT->value,
                'enrollment_key' => $node->agentEnrollmentKey?->name,
                'tags' => $node->tags,
                'hostname' => $node->agent_reported_facts['hostname'] ?? null,
                'source_ip' => $node->agent_reported_facts['observed_source_ip'] ?? null,
            ],
        );

        return [$node, $check];
    }

    /**
     * An installation the panel already has a row for, being re-keyed.
     *
     * Looks in both tables that can hold one. A node's columns are prefixed and
     * a relay's are not, which is the price of the node and its agent being one
     * record -- paid here, in one place, rather than by every reader.
     *
     * A node takes the cluster CA if it sent one, unless the system trust
     * store verifies its agent. Its agent has to carry the panel's Proxmox
     * calls, the only way the panel reaches the node's API, and answer the
     * address check. A node's agent and a relay both have to check the
     * panel's identity key. An older build is turned away before anything is
     * rotated, so the one already on the host keeps working.
     *
     * A node's address is checked once it is re-keyed, at the address and with
     * the TLS settings it already has, and only reported: an admin chose them.
     * A verified node with no CA is tried with the system trust store and
     * then the CA, as at self-registration, and keeps the CA only if that is
     * what verified it.
     * A node behind an agent address override is not checked, because
     * `anchor enroll` does not answer behind the operator's proxy.
     *
     * @param  array<string, mixed>  $report
     * @return array{0: Node|Relay, 1: AgentAddressCheck|null}
     */
    private function rotate(string $token, ?string $ca, array $report): array
    {
        $replacedCa = null;

        $installation = DB::transaction(function () use ($token, $ca, $report, &$replacedCa) {
            $hash = hash('sha256', $token);

            $node = Node::where('agent_enrollment_token_hash', $hash)->lockForUpdate()->first();
            $relay = $node === null
                ? Relay::where('enrollment_token_hash', $hash)->lockForUpdate()->first()
                : null;

            $installation = $node ?? $relay;
            $expiresAt = $node->agent_enrollment_expires_at ?? $relay?->enrollment_expires_at;

            if ($installation === null || $expiresAt?->isPast()) {
                throw new UnprocessableEntityHttpException('The enrollment token is invalid or expired.');
            }

            if ($node !== null) {
                AnchorSelfRegistrationService::ensureCurrentAgent($report);
            } else {
                AnchorSelfRegistrationService::ensurePanelIdentity($report);
            }

            $prefix = $node !== null ? 'agent_' : '';

            $installation->update([
                $prefix.'enrollment_token_hash' => null,
                $prefix.'enrollment_expires_at' => null,
                $prefix.'enrolled_at' => now(),
                /*
                 * Enrolling is the only path that hands the secret out, so it
                 * is the only place that can rotate it -- and it has to, or the
                 * enrollment token is a fresh courier delivering the same
                 * payload forever: any copy of anchor.toml that ever leaked
                 * stays valid, and re-enrolling, the one action that looks like
                 * remediation, hands the identical secret back.
                 *
                 * Rotating here makes "reissue the command, run it again" the
                 * remediation. The cost is deliberate: the previous
                 * installation's bearer stops matching immediately and its
                 * console sessions, signed with the old secret, die with it.
                 */
                $prefix.'secret' => Str::random(64),
                /*
                 * A node from before Anchor, upgraded from 5.x, has a row but
                 * no agent, so this is its first enrollment and it needs an
                 * id. Without one the config says `installation_id: null`,
                 * which `anchor enroll` can't read.
                 */
                ...($node !== null && $node->agent_uuid === null
                    ? ['agent_uuid' => (string) Str::uuid()]
                    : []),
                /*
                 * What the binary running `anchor enroll` can do, which is what
                 * the config written below has to suit. The stored list is
                 * whatever the build it replaced last reported.
                 */
                ...(is_array($report['capabilities'] ?? null)
                    ? [$prefix.'capabilities' => array_values($report['capabilities'])]
                    : []),
            ]);

            /*
             * A node verified through the system trust store has no CA, and
             * keeps none: that is checked below. One that isn't verified takes
             * it, for the relays and migration destinations that connect to
             * its agent and always verify.
             */
            if ($node !== null && $ca !== null && ($node->tls_ca !== null || ! $node->should_verify_tls)) {
                $replacedCa = $node->tls_ca === $ca ? null : $node->tls_ca;
                $node->update(['tls_ca' => $ca, 'pending_tls_ca' => null, 'pending_tls_ca_at' => null]);
            }

            return $installation;
        });

        if (! $installation instanceof Node || ! $installation->agentUrlIsDerived() || blank($installation->fqdn)) {
            return [$installation, null];
        }

        // Verified with no CA: the system trust store first, as at
        // self-registration, and the CA only if that fails.
        if ($ca !== null && $installation->should_verify_tls && $installation->tls_ca === null) {
            $check = $this->addressCheck->find([$installation->fqdn], $ca);

            if ($check->reached() && $check->ca !== null) {
                $installation->update(['tls_ca' => $check->ca]);
            }

            return [$installation, $check];
        }

        $check = $this->addressCheck->check($installation);

        // A node that joined a cluster has a new certificate, but the agent
        // running there serves the old one until this enrollment restarts it.
        if ($replacedCa !== null && $check->failureCode() === ConnectionErrorCode::TLS_ERROR) {
            $before = $this->addressCheck->check((clone $installation)->forceFill(['tls_ca' => $replacedCa]));

            return [$installation, $before->reached() ? $before : $check];
        }

        return [$installation, $check];
    }

    /**
     * What the agent writes to disk.
     *
     * `public_url` is deliberately absent. It describes how the *panel* reaches
     * the agent, the agent has never read it (it serves the same routes
     * regardless), and mirroring it into the TOML meant a correction could not
     * be made without re-enrolling the box.
     *
     * The settings the panel delivers in heartbeat replies start out here, with
     * the same revision, so a fresh install does not restart on its first
     * heartbeat to apply what it was just given.
     *
     * @return array<string, mixed>
     */
    private function config(Node|Relay $installation): array
    {
        $mode = $installation->anchorMode();
        $settings = $installation->anchorDeliveredSettings();

        return [
            'mode' => $mode->value,
            'listen_addr' => $settings['listen_addr']
                ?? ($mode === AnchorMode::AGENT ? '127.0.0.1:2115' : '0.0.0.0:2115'),
            'tls' => $settings['tls'] ?? 'off',
            'revision' => $installation->anchorSettingsRevision(),
            'installation_id' => $installation->anchorUuid(),
            'secret' => $installation->anchorSecret(),
            'panel_url' => $settings['panel_url'],
            'agent' => ['qm_path' => '/usr/sbin/qm'],
        ];
    }
}
