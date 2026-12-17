<?php

namespace App\Http\Requests\Admin\AddressBlockGroups;

use App\Http\Requests\BaseApiRequest;
use App\Models\AddressBlockGroup;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Validator;

class DetachNodeRequest extends BaseApiRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user()->can('detachNode', $this->route('address_block_group'));
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            // No validation rules needed as the params are in the route
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator) {
                /** @var AddressBlockGroup $pool */
                $pool = $this->route('address_block_group');
                $refusal = $pool->natPoolRefusal('Delete the NAT network to remove it.');

                if ($refusal !== null) {
                    $validator->errors()->add('node', $refusal);
                }
            },
        ];
    }
}
