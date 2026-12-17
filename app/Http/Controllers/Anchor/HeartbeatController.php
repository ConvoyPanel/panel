<?php

namespace App\Http\Controllers\Anchor;

use App\Http\Requests\Anchor\HeartbeatRequest;
use App\Models\Node;
use App\Models\Relay;
use App\Services\Anchor\ClusterCaService;
use Illuminate\Validation\ValidationException;

class HeartbeatController
{
    public function __invoke(HeartbeatRequest $request, ClusterCaService $clusterCa)
    {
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
            'version' => $request->string('version')->toString(),
            'protocol_min' => $request->integer('protocol.min'),
            'protocol_max' => $request->integer('protocol.max'),
            'capabilities' => $request->input('capabilities'),
            ...($request->has('config') ? [
                'config_revision' => $request->input('config.revision'),
                'config_error' => $request->filled('config.error') ? [
                    'revision' => (string) $request->input('config.error.revision'),
                    'message' => (string) $request->input('config.error.message'),
                ] : null,
            ] : []),
        ]);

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

        // The reply is how settings reach an installation: the panel is where
        // they are edited, and a build that predates this ignores the body.
        return response()->json([
            'config' => $installation->anchorConfigPayload(),
            ...($sendCa ? ['send_proxmox_ca' => true] : []),
        ]);
    }
}
