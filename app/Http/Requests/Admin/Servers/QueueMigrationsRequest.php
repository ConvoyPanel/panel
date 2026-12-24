<?php

namespace App\Http\Requests\Admin\Servers;

use App\Http\Requests\BaseApiRequest;

class QueueMigrationsRequest extends BaseApiRequest
{
    public const MAX_SERVERS = 500;

    public function rules(): array
    {
        return [
            'node_id' => 'required|integer|exists:nodes,id',
            /*
             * By UUID, in the order they move.
             */
            'servers' => ['required', 'array', 'min:1', 'max:'.self::MAX_SERVERS],
            'servers.*' => ['uuid', 'distinct', 'exists:servers,uuid'],
            /*
             * The storage and the network on that node for all of them. Left
             * out, each server goes where it would when it's moved alone.
             */
            'storage_id' => 'sometimes|nullable|integer',
            'network_interface_id' => 'sometimes|nullable|integer',
            /*
             * The servers whose addresses don't work there get new ones. Without
             * this, those aren't moved.
             */
            'acknowledge_address_change' => 'sometimes|boolean',
        ];
    }
}
