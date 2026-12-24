<?php

namespace App\Http\Controllers\Anchor;

use App\Enums\Anchor\PanelTlsMode;
use App\Enums\Node\NodeStatus;
use App\Http\Middleware\SignAnchorResponse;
use App\Http\Requests\Anchor\HeartbeatRequest;
use App\Jobs\Node\PollNodeStatusJob;
use App\Models\Node;
use App\Models\Relay;
use App\Services\Anchor\ClusterCaService;
use App\Services\Anchor\GuestNetworkSettings;
use App\Services\Anchor\PanelIdentity;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class HeartbeatController
{
    public function __invoke(
        HeartbeatRequest $request,
        ClusterCaService $clusterCa,
        GuestNetworkSettings $guests,
        PanelIdentity $identity,
    ) {
        /** @var Node|Relay $installation */
        $installation = $request->attributes->get('anchor');

        // A mismatch means this credential is being presented by something
        // other than the installation it was issued to.
        if ($request->string('mode')->toString() !== $installation->anchorMode()->value) {
            throw ValidationException::withMessages([
                'mode' => 'The reported mode does not match this Anchor installation.',
            ]);
        }

        $installation->recordAnchorHeartbeat([
            'heartbeat_url' => Str::limit($request->getSchemeAndHttpHost(), 255, ''),
            'version' => $request->string('version')->toString(),
            'protocol_min' => $request->integer('protocol.min'),
            'protocol_max' => $request->integer('protocol.max'),
            'capabilities' => $request->input('capabilities'),
            ...($request->has('config') ? [
                'config_revision' => $request->input('config.revision'),
                'config_error' => $request->filled('config.error') ? [
                    'revision' => (string) $request->input('config.error.revision'),
                    'message' => (string) $request->input('config.error.message'),
                    ...($request->boolean('config.error.retrying') ? ['retrying' => true] : []),
                ] : null,
            ] : []),
            // Left out until the panel has sent some, and after a new install.
            'guest_networks' => $request->filled('guest_networks') ? [
                'revision' => $request->input('guest_networks.revision'),
                'refused' => $request->input('guest_networks.refused', []),
                'allowed' => $request->input('guest_networks.allowed', []),
                'error' => $request->input('guest_networks.error'),
            ] : null,
            'tailnet_exposed' => $request->input('tailnet_exposed'),
            // An Anchor that doesn't send a key has none pinned. One that
            // couldn't check the panel's connection this time leaves out
            // panel_tls, and the last report stands.
            'panel_key' => $request->input('panel_key'),
            ...($request->filled('panel_tls') ? [
                'panel_tls_mode' => $request->enum('panel_tls.mode', PanelTlsMode::class),
                'panel_certificate_sha256' => $request->input('panel_tls.certificate_sha256'),
            ] : []),
        ]);

        // Anchor says it's there while the last check says it isn't, or there was none yet: look
        // now. Hearing from it isn't enough, because the way there may still be broken.
        if ($installation instanceof Node
            && ($installation->status_checked_at === null || $installation->status === NodeStatus::UNREACHABLE)) {
            PollNodeStatusJob::dispatch($installation->id);
        }

        // Anchor leaves settings alone whose revision it knows, so they get a new one. It restarts to
        // apply them, and one that can't isn't asked again right away.
        if ($installation instanceof Node
            && $installation->anchorSettingsDrifted()
            && Cache::add("node:{$installation->id}:settings-resent", true, now()->addHour())) {
            $installation->increment('agent_settings_resent');
        }

        // An agent that doesn't report a fingerprint is taken to have the CA
        // the panel holds.
        $sendCa = $installation instanceof Node
            && $request->filled('proxmox_ca_fingerprint')
            && $clusterCa->observe(
                $installation,
                $request->string('proxmox_ca_fingerprint')->toString(),
                // Input trimming takes the PEM's final newline; a PEM file ends in one.
                $request->filled('proxmox_ca') ? trim($request->string('proxmox_ca')->toString())."\n" : null,
            );

        $guestNetworks = $installation instanceof Node ? $guests->for($installation) : null;

        // The reply is how settings reach an installation: the panel is where
        // they are edited, and a build that predates this ignores the body.
        return response()->json([
            'config' => $installation->anchorConfigPayload(),
            ...($guestNetworks !== null ? ['guest_networks' => $guestNetworks] : []),
            ...($sendCa ? ['send_proxmox_ca' => true] : []),
            // Signed with the rest of the reply. Carries the certificates the
            // key vouches for and, to an installation on the old key, a
            // pending rotation.
            'panel_identity' => $identity->document(SignAnchorResponse::signer($request)),
        ]);
    }
}
