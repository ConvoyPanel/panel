<?php

namespace App\Http\Requests\Admin\Servers\Settings;

use App\Http\Requests\BaseApiRequest;

class UpdateHardwareRequest extends BaseApiRequest
{
    public function rules(): array
    {
        return [
            // A QEMU CPU model by name, such as host, x86-64-v2-AES or EPYC-v4. Proxmox has the
            // last word on which exist; this only keeps the name to the characters one uses.
            'cpu_type' => ['sometimes', 'string', 'max:64', 'regex:/^[A-Za-z0-9][A-Za-z0-9_.+-]*$/'],
            'start_on_boot' => 'sometimes|boolean',
            'qemu_agent' => 'sometimes|boolean',
        ];
    }

    public function messages(): array
    {
        return [
            'cpu_type.regex' => __('Use a CPU model name, such as host or x86-64-v2-AES.'),
        ];
    }
}
