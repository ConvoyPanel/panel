<?php

namespace App\Http\Requests\Admin\Servers\Settings;

use App\Http\Requests\BaseApiRequest;
use App\Models\Server;
use App\Rules\Hostname;
use App\Rules\NoBidiControls;
use App\Rules\OwnerIsNotAGuest;
use App\Rules\OwnerIsNotSuspended;
use App\Support\NodeTags;

class UpdateGeneralInfoRequest extends BaseApiRequest
{
    public function rules(): array
    {
        $server = $this->parameter('server', Server::class);
        $rules = Server::getRulesForUpdate($server);

        return $this->requiredToOptional([
            'name' => [...$rules['name'], new NoBidiControls],
            'external_id' => $rules['external_id'],
            ...NodeTags::rules(),
            'hostname' => [...$rules['hostname'], ...[new Hostname]],
            'user_id' => [...$rules['user_id'], new OwnerIsNotAGuest, new OwnerIsNotSuspended($server->user_id)],
            // Not `vmid` or `lifecycle`: both describe the guest on Proxmox, and writing either
            // here would only change the panel's record of it. A VMID changes by migration; a
            // lifecycle moves by installing, restoring, migrating or deleting.
        ]);
    }

    protected function prepareForValidation(): void
    {
        parent::prepareForValidation();

        if ($this->has('tags')) {
            $this->merge(['tags' => NodeTags::normalize($this->input('tags'))]);
        }
    }
}
