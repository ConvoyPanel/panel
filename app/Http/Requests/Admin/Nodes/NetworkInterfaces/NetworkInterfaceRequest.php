<?php

namespace App\Http\Requests\Admin\Nodes\NetworkInterfaces;

use App\Http\Requests\BaseApiRequest;
use App\Models\NetworkInterface;
use Illuminate\Support\Arr;
use Illuminate\Validation\Validator;

class NetworkInterfaceRequest extends BaseApiRequest
{
    public function rules(): array
    {
        return Arr::except(NetworkInterface::getRules(), ['node_id']);
    }

    public function after(): array
    {
        return [
            function (Validator $validator) {
                $networkInterface = $this->route('network_interface');
                $isVlanAware = $this->has('is_vlan_aware')
                    ? $this->boolean('is_vlan_aware')
                    : ($networkInterface instanceof NetworkInterface && $networkInterface->is_vlan_aware);

                if ($this->filled('vlan_tag') && ! $isVlanAware) {
                    $validator->errors()->add(
                        'vlan_tag',
                        'The network interface must be marked VLAN-aware before assigning a VLAN tag.',
                    );
                }

                // A NAT network's name is its SDN vnet's, and the vnet is never VLAN-aware.
                if ($networkInterface instanceof NetworkInterface && $networkInterface->isManagedNat()) {
                    if ($this->has('name') && $this->input('name') !== $networkInterface->name) {
                        $validator->errors()->add('name', 'A NAT network can’t be renamed.');
                    }

                    if ($isVlanAware) {
                        $validator->errors()->add('is_vlan_aware', 'A NAT network can’t be VLAN-aware.');
                    }
                }

                $start = $this->integer('port_forward_start');
                $end = $this->integer('port_forward_end');

                if ($this->filled('port_forward_start') && $this->filled('port_forward_end') && $start <= $end) {
                    foreach (NetworkInterface::RESERVED_PORTS as [$from, $to]) {
                        if ($start <= $to && $end >= $from) {
                            $ports = $from === $to ? "port {$from}" : "ports {$from}–{$to}";
                            $validator->errors()->add(
                                'port_forward_start',
                                "The range includes {$ports}, which the node uses itself.",
                            );

                            break;
                        }
                    }
                }
            },
        ];
    }
}
