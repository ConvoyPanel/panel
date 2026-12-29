<?php

namespace App\Http\Controllers\Admin\Images;

use App\Enums\Node\NodeStatus;
use App\Models\Node;
use App\Services\Anchor\AnchorSchemaService;
use App\Services\Images\OsProfiles;
use App\Support\Database\ColumnValue;
use Illuminate\Http\Request;

/**
 * Proxmox's own parameter definitions, for the hardware form to build itself
 * from.
 *
 * Shipping this to the client is what keeps the form honest: the selects are
 * populated from PVE's enums, the help text is PVE's own description, and a
 * field the running Proxmox does not accept never appears. Nobody edits JSON,
 * and nobody maintains a second copy of Proxmox's rules by hand.
 */
class ImageSchemaController
{
    /** How many nodes are asked before the panel's own copy is used. */
    private const NODES_TO_ASK = 3;

    /** @response array{data: array{node_id: ?int, parameters: array<string, array<string, mixed>>, meta_keys: list<string>, defaults: array<string, array<string, mixed>>}} */
    public function __invoke(Request $request, AnchorSchemaService $schemas)
    {
        // One that isn't an ID names no node, like one that doesn't exist. An image belongs to no
        // node, so for one any that answers will do.
        $nodeId = ColumnValue::bigint($request->query('node_id'));
        $nodes = $request->filled('node_id')
            ? Node::query()->whereKey($nodeId)->get()
            : Node::query()->where('status', NodeStatus::ONLINE)->orderBy('id')->limit(self::NODES_TO_ASK)->get();
        $node = $nodes->first(fn (Node $node): bool => $schemas->read($node) !== null);

        return ['data' => [
            // Whose rules these are, so the UI can say so rather than implying
            // every node agrees. Null is the panel's own copy.
            'node_id' => $node?->id,
            'parameters' => $schemas->forNode($node),
            // The panel's own keys. They name slots rather than carrying
            // Proxmox values, so the form has to render them itself.
            'meta_keys' => OsProfiles::META_KEYS,
            'defaults' => collect(['l26', 'win11'])
                ->mapWithKeys(fn (string $ostype): array => [$ostype => OsProfiles::defaults($ostype)])
                ->all(),
        ]];
    }
}
