<?php

namespace App\Http\Requests\Client\Servers\PortForwards;

use App\Enums\Network\PortForwardProtocol;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StorePortForwardRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('manageFirewall', $this->route('server'));
    }

    public function rules(): array
    {
        return [
            'protocol' => ['required', Rule::enum(PortForwardProtocol::class)],
            // Left out, the first free port in the range is used.
            'public_port' => ['nullable', 'integer', 'min:1', 'max:65535'],
            'private_port' => ['required', 'integer', 'min:1', 'max:65535'],
            'description' => ['nullable', 'string', 'max:191'],
        ];
    }
}
