<?php

namespace App\Http\Requests\Client\Servers\PortForwards;

use Illuminate\Foundation\Http\FormRequest;

class DeletePortForwardRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('manageFirewall', $this->route('server'));
    }

    public function rules(): array
    {
        return [];
    }
}
