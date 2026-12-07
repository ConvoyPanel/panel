<?php

namespace App\Http\Requests\Client\Servers\PortForwards;

class UpdatePortForwardRequest extends StorePortForwardRequest
{
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'public_port' => ['required', 'integer', 'min:1', 'max:65535'],
        ];
    }
}
