<?php

namespace App\Http\Requests\Client\Servers\Settings;

use App\Http\Requests\BaseApiRequest;
use App\Models\Server;

class UpdateBootOrderRequest extends BaseApiRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('updateBootOrder', $this->parameter('server', Server::class));
    }

    public function rules(): array
    {
        return [
            'boot_order' => 'array|present|max:64',
            // The devices Proxmox can boot from. The names are joined into its `boot` option, so
            // nothing else can be let through.
            'boot_order.*' => [
                'string',
                'distinct',
                'regex:/^(ide[0-3]|sata[0-5]|scsi([12]?\d|30)|virtio(\d|1[0-5])|(net|usb|hostpci)\d{1,2})$/D',
            ],
        ];
    }
}
