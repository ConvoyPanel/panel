<?php

namespace App\Http\Requests\Admin\AddressBlockGroups;

use App\Http\Requests\BaseApiRequest;
use App\Models\AddressBlockGroup;
use App\Models\NetworkInterface;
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
                $refusal = $pool->natPoolRefusal('It can’t be attached anywhere else.');

                if ($refusal !== null) {
                    $validator->errors()->add('network_interface_id', $refusal);

                    return;
                }

                $interface = NetworkInterface::query()->find($this->integer('network_interface_id'));

                if ($interface?->isManagedNat()) {
                    $validator->errors()->add(
                        'network_interface_id',
                        "{$interface->name} is a NAT network, which only uses the pool made with it.",
                    );
                }
            },
        ];
    }
}
