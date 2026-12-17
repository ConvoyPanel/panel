<?php

namespace App\Http\Requests\Anchor;

use Illuminate\Foundation\Http\FormRequest;

class HeartbeatRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'version' => ['required', 'string', 'max:191'],
            'mode' => ['required', 'string', 'in:agent,relay'],
            'protocol.min' => ['required', 'integer', 'min:1'],
            'protocol.max' => ['required', 'integer', 'gte:protocol.min'],
            'capabilities' => ['required', 'array'],
            'capabilities.*' => ['string', 'max:191'],
            // Sent by builds that take their settings from the panel.
            'config' => ['sometimes', 'nullable', 'array'],
            'config.revision' => ['nullable', 'string', 'max:64'],
            'config.error' => ['nullable', 'array'],
            'config.error.revision' => ['required_with:config.error', 'string', 'max:64'],
            'config.error.message' => ['required_with:config.error', 'string', 'max:2000'],
            // Sent by agents that keep the cluster CA current. The CA itself
            // only when the last reply asked for it.
            'proxmox_ca_fingerprint' => ['sometimes', 'nullable', 'string', 'regex:/^[0-9A-Fa-f]{2}(:[0-9A-Fa-f]{2}){31}$/'],
            'proxmox_ca' => ['sometimes', 'nullable', 'string', 'max:65536'],
        ];
    }
}
