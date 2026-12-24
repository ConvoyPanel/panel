<?php

namespace App\Http\Requests\Admin\Servers;

use App\Enums\Server\MigrationTransport;
use App\Http\Requests\BaseApiRequest;
use Illuminate\Validation\Rule;

class MigrateServerRequest extends BaseApiRequest
{
    public function rules(): array
    {
        return [
            'node_id' => 'required|integer|exists:nodes,id',
            /*
             * The operator saying, in as many words, that the guest's IP is
             * about to change. Ignored for a preserving migration, and refused
             * without it for a reallocating one -- the panel computes the
             * disposition, so this is an acknowledgement rather than a choice.
             */
            'acknowledge_address_change' => 'sometimes|boolean',
            /*
             * `cluster` (`qm migrate`) or `anchor`. Left out, a member of the
             * server's cluster gets `qm migrate` and any other node Anchor.
             */
            'transport' => ['sometimes', 'nullable', Rule::enum(MigrationTransport::class)],
            /*
             * The storage on that node the disks go to. Left out, one with the
             * name of the server's own storage, or the only one that has room.
             */
            'storage_id' => 'sometimes|nullable|integer',
            /*
             * The network on that node. Left out, one that the server's
             * addresses work on, or else one that can give it new ones.
             */
            'network_interface_id' => 'sometimes|nullable|integer',
        ];
    }
}
