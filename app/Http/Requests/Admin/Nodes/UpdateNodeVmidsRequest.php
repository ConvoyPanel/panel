<?php

namespace App\Http\Requests\Admin\Nodes;

use App\Http\Requests\BaseApiRequest;
use App\Services\Servers\VmidAllocator;

/**
 * The range a node's scope hands VMIDs out from. Either end may be left
 * empty: no start means Proxmox's next free VMID, no end means Proxmox's
 * highest.
 */
class UpdateNodeVmidsRequest extends BaseApiRequest
{
    public function rules(): array
    {
        $bounds = 'between:'.VmidAllocator::MIN.','.VmidAllocator::MAX;

        return [
            'range_start' => ['present', 'nullable', 'integer', $bounds],
            'range_end' => [
                'present', 'nullable', 'integer', $bounds,
                ...($this->filled('range_start') ? ['gte:range_start'] : []),
            ],
        ];
    }
}
