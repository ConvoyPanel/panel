<?php

namespace App\Http\Requests\Admin\Servers;

use App\Http\Requests\BaseApiRequest;
use App\Support\NodeTags;

/** The same names and units as creating a server, in the query string. */
class ShowServerPlacementRequest extends BaseApiRequest
{
    public function rules(): array
    {
        return [
            'node_id' => 'nullable|integer|exists:nodes,id',
            ...NodeTags::rules('node_tags'),
            'storage_id' => 'nullable|integer|exists:storages,id',
            'cpu' => 'nullable|integer|min:1',
            'memory' => 'nullable|integer|min:1',
            'disk' => 'nullable|integer|min:1',
            'network_interface_id' => 'nullable|integer|exists:network_interfaces,id',
            'vlan_tag' => 'nullable|integer|min:1|max:4094',
            'addresses_ipv4_count' => 'nullable|integer|min:0|max:100',
            'addresses_ipv6_count' => 'nullable|integer|min:0|max:100',
        ];
    }

    protected function prepareForValidation(): void
    {
        parent::prepareForValidation();

        if ($this->has('node_tags')) {
            $this->merge(['node_tags' => NodeTags::normalize($this->input('node_tags'))]);
        }
    }
}
