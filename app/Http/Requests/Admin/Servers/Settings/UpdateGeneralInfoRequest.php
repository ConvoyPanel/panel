<?php

namespace App\Http\Requests\Admin\Servers\Settings;

use App\Http\Requests\BaseApiRequest;
use App\Models\Server;
use App\Rules\Hostname;
use App\Rules\OwnerIsNotAGuest;

class UpdateGeneralInfoRequest extends BaseApiRequest
{
    public function rules(): array
    {
        $rules = Server::getRulesForUpdate($this->parameter('server', Server::class));

        return $this->requiredToOptional([
            'name' => $rules['name'],
            'external_id' => $rules['external_id'],
            'hostname' => [...$rules['hostname'], ...[new Hostname]],
            'user_id' => [...$rules['user_id'], new OwnerIsNotAGuest],
            // Not `vmid` or `lifecycle`: both describe the guest on Proxmox, and writing either
            // here would only change the panel's record of it. A VMID changes by migration; a
            // lifecycle moves by installing, restoring, migrating or deleting.
        ]);
    }
}
