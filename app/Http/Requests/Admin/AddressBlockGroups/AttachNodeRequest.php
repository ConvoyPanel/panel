<?php

namespace App\Http\Requests\Admin\AddressBlockGroups;

use App\Http\Requests\BaseApiRequest;
use App\Models\AddressBlockGroup;
use App\Models\NetworkInterface;
use App\Services\Addresses\BlockOverlapService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Validator;

class AttachNodeRequest extends BaseApiRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user()->can('attachNode', $this->route('address_block_group'));
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'network_interface_id' => 'required|integer|exists:network_interfaces,id',
            // The VLAN the pool serves on a VLAN-aware bridge. Null is any VLAN.
            'vlan_tag' => 'sometimes|nullable|integer|min:1|max:4094',
        ];
    }

    /**
     * A NAT network and its pool only go together: the pool's block is the
     * network's subnet in Proxmox, and the node translates nothing else.
     */
    public function after(): array
    {
        return [
            function (Validator $validator) {
                /** @var AddressBlockGroup $pool */
                $pool = $this->route('address_block_group');
                $refusal = $pool->natPoolRefusal(__('It can’t be attached anywhere else.'));

                if ($refusal !== null) {
                    $validator->errors()->add('network_interface_id', $refusal);

                    return;
                }

                $interface = NetworkInterface::query()->find($this->integer('network_interface_id'));

                if ($interface?->isManagedNat()) {
                    $validator->errors()->add(
                        'network_interface_id',
                        __(':interface is a NAT network, which only uses the pool made with it.', ['interface' => $interface->name]),
                    );

                    return;
                }

                if ($this->filled('vlan_tag') && $interface !== null && ! $interface->is_vlan_aware) {
                    $validator->errors()->add('vlan_tag', __(":interface isn't VLAN-aware, so a pool on it can't be kept to a VLAN.", ['interface' => $interface->name]));
                }

                if ($interface === null || $validator->errors()->isNotEmpty()) {
                    return;
                }

                $refusal = app(BlockOverlapService::class)->attachRefusal(
                    $pool,
                    $interface,
                    $this->filled('vlan_tag') ? $this->integer('vlan_tag') : null,
                );

                if ($refusal !== null) {
                    $validator->errors()->add('network_interface_id', $refusal);
                }
            },
        ];
    }
}
