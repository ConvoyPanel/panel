<?php

namespace App\Http\Requests\Admin\AddressBlockGroups;

use App\Http\Requests\BaseApiRequest;
use App\Models\Node;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;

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
        $node = $this->route('node');

        return [
            // One bridge of the node, or every bridge when left out.
            'network_interface_id' => [
                'sometimes',
                'integer',
                Rule::exists('network_interfaces', 'id')->where('node_id', $node instanceof Node ? $node->id : $node),
            ],
        ];
    }
}
