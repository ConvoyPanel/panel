<?php

namespace App\Http\Requests\Admin\Nodes;

use App\Http\Requests\BaseApiRequest;
use App\Models\NetworkInterface;

class DeleteNetworkInterfaceRequest extends BaseApiRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('delete', $this->parameter('network_interface', NetworkInterface::class));
    }

    /** @return array{} */
    public function rules(): array
    {
        return [];
    }
}
