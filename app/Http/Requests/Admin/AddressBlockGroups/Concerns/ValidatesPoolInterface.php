<?php

namespace App\Http\Requests\Admin\AddressBlockGroups\Concerns;

use App\Models\NetworkInterface;
use Illuminate\Contracts\Validation\Validator;

/** What a bridge has to be for a pool to serve the servers on it. */
trait ValidatesPoolInterface
{
    /** @return array<string, string> */
    protected function poolInterfaceRules(): array
    {
        return [
            'network_interface_id' => 'required|integer|exists:network_interfaces,id',
            // The VLAN the pool serves on a VLAN-aware bridge. Null is any VLAN.
            'vlan_tag' => 'sometimes|nullable|integer|min:1|max:4094',
        ];
    }

    /** The bridge, once it has passed. Null adds the reason to $validator, unless its id is wrong already. */
    protected function poolInterface(Validator $validator): ?NetworkInterface
    {
        if ($validator->errors()->hasAny(['network_interface_id', 'vlan_tag'])) {
            return null;
        }

        $interface = NetworkInterface::query()->find($this->integer('network_interface_id'));

        if ($interface === null) {
            return null;
        }

        if ($interface->isManagedNat()) {
            $validator->errors()->add(
                'network_interface_id',
                __(':interface is a NAT network, which only uses the pool made with it.', ['interface' => $interface->name]),
            );

            return null;
        }

        if ($this->poolVlanTag() !== null && ! $interface->is_vlan_aware) {
            $validator->errors()->add('vlan_tag', __(":interface isn't VLAN-aware, so a pool on it can't be kept to a VLAN.", ['interface' => $interface->name]));

            return null;
        }

        return $interface;
    }

    public function poolVlanTag(): ?int
    {
        return $this->filled('vlan_tag') ? $this->integer('vlan_tag') : null;
    }
}
