<?php

namespace App\Http\Requests\Admin\Nodes\NetworkInterfaces;

use App\Http\Requests\BaseApiRequest;

class UpdateNodeAccessRequest extends BaseApiRequest
{
    public function rules(): array
    {
        return [
            'is_blocked' => ['required', 'boolean'],
            // They keep Anchor's port and Proxmox's, such as a server the node is managed from.
            'allowed_addresses' => ['sometimes', 'array', 'list', 'max:16'],
            'allowed_addresses.*' => ['required', 'string', 'ip', 'distinct'],
            // Servers that use the node for DNS get other nameservers, and the block waits until
            // each has started with them.
            'replace_nameservers' => ['sometimes', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'allowed_addresses.*.ip' => __(':input isn\'t an IP address.'),
        ];
    }
}
