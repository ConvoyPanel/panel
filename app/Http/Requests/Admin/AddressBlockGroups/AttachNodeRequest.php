<?php

namespace App\Http\Requests\Admin\AddressBlockGroups;

use App\Http\Requests\Admin\AddressBlockGroups\Concerns\ValidatesPoolInterface;
use App\Http\Requests\BaseApiRequest;
use App\Models\AddressBlockGroup;
use App\Services\Addresses\BlockOverlapService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Validator;

class AttachNodeRequest extends BaseApiRequest
{
    use ValidatesPoolInterface;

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
        return $this->poolInterfaceRules();
    }

    /**
     * A NAT network and its pool only go together: the pool's block is the
     * network's subnet in Proxmox, and the node translates nothing else.
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                /** @var AddressBlockGroup $pool */
                $pool = $this->route('address_block_group');
                $refusal = $pool->natPoolRefusal(__('It can’t be attached anywhere else.'));

                if ($refusal !== null) {
                    $validator->errors()->add('network_interface_id', $refusal);

                    return;
                }

                $interface = $this->poolInterface($validator);

                if ($interface === null || $validator->errors()->isNotEmpty()) {
                    return;
                }

                $refusal = app(BlockOverlapService::class)->attachRefusal($pool, $interface, $this->poolVlanTag());

                if ($refusal !== null) {
                    $validator->errors()->add('network_interface_id', $refusal);
                }
            },
        ];
    }
}
