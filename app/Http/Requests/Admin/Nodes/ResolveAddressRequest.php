<?php

namespace App\Http\Requests\Admin\Nodes;

use App\Http\Requests\BaseApiRequest;
use App\Models\Node;
use App\Rules\NetworkInterfaceBelongsToNode;

class ResolveAddressRequest extends BaseApiRequest
{
    public function rules(): array
    {
        $node = $this->parameter('node', Node::class);

        return [
            'ip' => ['required', 'string', 'max:64'],
            'network_interface_id' => ['nullable', 'integer', new NetworkInterfaceBelongsToNode($node->id)],
        ];
    }
}
