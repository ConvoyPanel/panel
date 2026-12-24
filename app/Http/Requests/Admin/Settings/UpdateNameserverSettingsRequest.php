<?php

namespace App\Http\Requests\Admin\Settings;

use App\Http\Requests\BaseApiRequest;

class UpdateNameserverSettingsRequest extends BaseApiRequest
{
    public function rules(): array
    {
        return [
            // A guest's resolver reads no more than three.
            'ipv4' => ['required', 'array', 'list', 'min:1', 'max:3'],
            'ipv4.*' => ['required', 'string', 'ipv4', 'distinct'],
            'ipv6' => ['required', 'array', 'list', 'min:1', 'max:3'],
            'ipv6.*' => ['required', 'string', 'ipv6', 'distinct'],
        ];
    }

    public function messages(): array
    {
        return [
            // Named by what was typed: "ipv4.0" is nothing on the page.
            'ipv4.*.ipv4' => __(':input isn\'t an IPv4 address.'),
            'ipv6.*.ipv6' => __(':input isn\'t an IPv6 address.'),
        ];
    }
}
