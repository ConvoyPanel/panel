<?php

namespace App\Http\Requests\Admin\Nodes\NetworkInterfaces;

use Closure;
use IPLib\Address\Type;
use IPLib\Factory as IPFactory;
use IPLib\Range\RangeInterface;
use IPLib\Range\Type as RangeType;

class NatNetworkRequest extends NetworkInterfaceRequest
{
    public function rules(): array
    {
        $rules = parent::rules();
        unset($rules['is_vlan_aware'], $rules['vlan_tag']);

        // PVE's limit for SDN zone and vnet ids, lowercased: the vnet becomes a
        // Linux bridge, and a name differing only in case would be confusing.
        $rules['name'] = ['required', 'string', 'min:2', 'max:8', 'regex:/^[a-z][a-z0-9]*$/'];
        $rules['cidr'] = ['required', 'string', function (string $attribute, mixed $value, Closure $fail): void {
            $range = is_string($value) ? IPFactory::parseRangeString(trim($value)) : null;

            if ($range === null || $range->getAddressType() !== Type::T_IPv4 || ! str_contains((string) $value, '/')) {
                $fail(__('Enter an IPv4 network in CIDR form, such as 10.10.0.0/24.'));

                return;
            }

            if ($range->getRangeType() !== RangeType::T_PRIVATENETWORK) {
                $fail(__('Use a private network: 10.0.0.0/8, 172.16.0.0/12 or 192.168.0.0/16.'));

                return;
            }

            $prefix = $range->getNetworkPrefix();

            if ($prefix < 16 || $prefix > 29) {
                $fail(__('Use a network between /16 and /29.'));
            }
        }];

        return $rules;
    }

    public function messages(): array
    {
        return [
            'name.regex' => __('Use lowercase letters and digits, starting with a letter.'),
        ];
    }

    /** The network, normalized to its network address. */
    public function subnet(): RangeInterface
    {
        /** @var RangeInterface $range */
        $range = IPFactory::parseRangeString(trim($this->string('cidr')->toString()));

        return $range;
    }
}
