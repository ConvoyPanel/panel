<?php

namespace App\Http\Requests\Admin\Addresses;

use App\Http\Requests\BaseApiRequest;

class ReserveAddressRequest extends BaseApiRequest
{
    public function rules(): array
    {
        return [
            // Why it's held, for whoever finds it next.
            'note' => 'sometimes|nullable|string|max:191',
        ];
    }
}
