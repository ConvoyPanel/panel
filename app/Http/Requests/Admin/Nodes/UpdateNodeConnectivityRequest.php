<?php

namespace App\Http\Requests\Admin\Nodes;

use App\Http\Requests\BaseApiRequest;

/**
 * The three overrides a node's connectivity can carry. Each is optional, and
 * null clears it back to the default: the node's own address for the agent,
 * the panel-wide panel URL, and the panel-wide default relay.
 */
class UpdateNodeConnectivityRequest extends BaseApiRequest
{
    public function rules(): array
    {
        return [
            'agent_public_url' => ['sometimes', 'nullable', 'url:http,https', 'max:2048'],
            'agent_panel_url_override' => ['sometimes', 'nullable', 'url:http,https', 'max:2048'],
            'relay_id' => ['sometimes', 'nullable', 'integer', 'exists:relays,id'],
        ];
    }
}
