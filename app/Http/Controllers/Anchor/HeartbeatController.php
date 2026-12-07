<?php

namespace App\Http\Controllers\Anchor;

use App\Http\Requests\Anchor\HeartbeatRequest;
use App\Jobs\Node\PollNodeStatusJob;
use App\Models\Node;
use App\Models\Relay;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

class HeartbeatController
{
    public function __invoke(HeartbeatRequest $request)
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

        // A node that enrolled itself is reachable only now that its agent is
        // up, so the poll that finds its address runs now rather than at the
        // next minute. Once a minute at most: each try can wait out a timeout
        // per address, and the scheduled poll keeps trying after that.
        if (
            $installation instanceof Node
            && $installation->isFindingAddress()
            && Cache::add("node:{$installation->id}:finding-address", true, 60)
        ) {
            PollNodeStatusJob::dispatch($installation->id);
        }

        // The reply is how settings reach an installation: the panel is where
        // they are edited, and a build that predates this ignores the body.
        return response()->json(['config' => $installation->anchorConfigPayload()]);
    }
}
