<?php

namespace App\Http\Requests\Admin\Nodes\NetworkInterfaces;

use App\Http\Requests\BaseApiRequest;
use App\Models\NetworkInterface;
use App\Models\Vlan;
use App\Rules\NoBidiControls;
use App\Services\Nodes\BridgeSyncService;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class VlanRequest extends BaseApiRequest
{
    public function rules(): array
    {
        $rules = Vlan::getRules();

        // A tag identifies a VLAN within its bridge, so uniqueness is scoped
        // to the interface — the same tag on two different bridges is two
        // unrelated VLANs, which is normal.
        $rules['tag'][] = Rule::unique('vlans', 'tag')
            ->where('network_interface_id', $this->networkInterface()->id)
            ->ignore($this->route('vlan'));

        $rules['name'][] = new NoBidiControls;

        return $rules;
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $interface = $this->networkInterface();
                $bridge = app(BridgeSyncService::class)->refresh($interface);

                if (! $interface->is_vlan_aware) {
                    $validator->errors()->add('tag', $bridge !== null
                        ? __(':interface isn’t VLAN-aware in Proxmox. Turn on VLAN aware for it in Proxmox, then declare VLANs on it.', ['interface' => $interface->name])
                        : __('The network interface must be marked VLAN-aware before declaring VLANs on it.'));

                    return;
                }

                // Only a new tag is held to the list, so a VLAN that Proxmox
                // stopped allowing can still be renamed or described.
                $vlan = $this->route('vlan');
                $tag = $this->integer('tag');
                $isNewTag = ! $vlan instanceof Vlan || $vlan->tag !== $tag;

                if ($isNewTag && $this->filled('tag') && ! $interface->carriesVlan($tag)) {
                    $validator->errors()->add(
                        'tag',
                        __(':interface only allows VLAN tags :tags in Proxmox.', ['interface' => $interface->name, 'tags' => $interface->allowedVlanTags()?->describe()]),
                    );
                }
            },
        ];
    }

    private function networkInterface(): NetworkInterface
    {
        return $this->parameter('network_interface', NetworkInterface::class);
    }
}
