<?php

namespace App\Http\Requests\Admin\Addresses;

use App\Http\Requests\BaseApiRequest;

class AssignAddressRequest extends BaseApiRequest
{
    public function rules(): array
    {
        return [
            'address' => 'required|ip',
            'server_id' => 'required|integer|exists:servers,id',
        ];
    }
}
