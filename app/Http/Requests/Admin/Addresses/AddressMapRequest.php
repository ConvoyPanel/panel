<?php

namespace App\Http\Requests\Admin\Addresses;

use App\Http\Requests\BaseApiRequest;

class AddressMapRequest extends BaseApiRequest
{
    public function rules(): array
    {
        return [
            // Which part of a large block to draw: any address in it.
            'at' => 'sometimes|nullable|ip',
            // An address, a range, a server's name or a note to find.
            'find' => 'sometimes|nullable|string|max:191',
        ];
    }
}
