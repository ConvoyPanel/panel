<?php

namespace App\Http\Requests\Client\Servers\Settings;

use Illuminate\Foundation\Http\FormRequest;

class UpdateNetworkRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('updateNetworkSettings', $this->route('server'));
    }

    public function rules(): array
    {
        return [
            // As many as a pool or a node sets. A resolver reads the first three.
            'nameservers' => ['array', 'present', 'max:3'],
            'nameservers.*' => ['required', 'string', 'ip'],
        ];
    }

    public function messages(): array
    {
        return [
            // Named by what was typed: "nameservers.0" is nothing on the page.
            'nameservers.*.ip' => __(':input isn\'t an IP address.'),
        ];
    }
}
