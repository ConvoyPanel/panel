<?php

namespace App\Http\Requests\Anchor;

use App\Enums\Anchor\PanelTlsMode;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Enum;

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
            // It tries them again by itself. Otherwise they are refused for good.
            'config.error.retrying' => ['sometimes', 'boolean'],
            // Sent by agents that were told to keep guests off the node.
            'guest_networks' => ['sometimes', 'nullable', 'array'],
            'guest_networks.revision' => ['nullable', 'string', 'max:64'],
            'guest_networks.refused' => ['sometimes', 'array'],
            'guest_networks.refused.*.bridge' => ['required', 'string'],
            'guest_networks.refused.*.reason' => ['required', 'string'],
            'guest_networks.allowed' => ['sometimes', 'array'],
            'guest_networks.allowed.*.bridge' => ['required', 'string'],
            'guest_networks.allowed.*.address' => ['required', 'string'],
            'guest_networks.error' => ['nullable', 'string'],
            'tailnet_exposed' => ['sometimes', 'nullable', 'array'],
            'tailnet_exposed.*.bridge' => ['required', 'string'],
            'tailnet_exposed.*.rule' => ['required', 'string'],
            // Sent by agents that keep the cluster CA current. The CA itself
            // only when the last reply asked for it.
            'proxmox_ca_fingerprint' => ['sometimes', 'nullable', 'string', 'regex:/^[0-9A-Fa-f]{2}(:[0-9A-Fa-f]{2}){31}$/'],
            'proxmox_ca' => ['sometimes', 'nullable', 'string', 'max:65536'],
            // Sent by builds that check the panel's identity key: the id of
            // the key pinned, and how the connection to the panel was verified.
            'panel_key' => ['sometimes', 'nullable', 'string', 'regex:/^[0-9a-f]{16}$/'],
            'panel_tls' => ['sometimes', 'nullable', 'array'],
            'panel_tls.mode' => ['required_with:panel_tls', new Enum(PanelTlsMode::class)],
            'panel_tls.certificate_sha256' => ['sometimes', 'nullable', 'string', 'regex:/^[0-9a-f]{64}$/'],
        ];
    }
}
