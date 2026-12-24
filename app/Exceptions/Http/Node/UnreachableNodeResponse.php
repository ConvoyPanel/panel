<?php

namespace App\Exceptions\Http\Node;

use App\Models\Node;
use App\Models\Server;
use App\Support\Api\Area;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The 503 for a request that needed a node which didn't answer. The error
 * itself names the node's address, so it stays in the log.
 */
final class UnreachableNodeResponse
{
    /** Null when the request isn't about a server or a node, or wants a page. */
    public static function for(Request $request, ?Node $node = null): ?JsonResponse
    {
        if (! $request->expectsJson()) {
            return null;
        }

        $node ??= $request->route('node');

        $message = match (true) {
            $request->route('server') instanceof Server => __("Convoy couldn't reach the server's node."),
            // Only the admin area names nodes.
            $node instanceof Node && Area::of($request) !== Area::CLIENT => __("Convoy couldn't reach :node.", ['node' => $node->display_name]),
            $node instanceof Node => __("Convoy couldn't reach the node."),
            default => null,
        };

        return $message === null ? null : new JsonResponse([
            'message' => $message,
            'code' => 'node_unreachable',
        ], JsonResponse::HTTP_SERVICE_UNAVAILABLE);
    }
}
