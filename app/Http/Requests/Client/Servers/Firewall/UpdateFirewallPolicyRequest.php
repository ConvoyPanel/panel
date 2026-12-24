<?php

namespace App\Http\Requests\Client\Servers\Firewall;

use App\Exceptions\Http\RefusedException;
use App\Models\FirewallPolicy;
use Illuminate\Foundation\Http\FormRequest;

/**
 * A client turning a firewall policy off or back on for their own server,
 * which the admin has to have allowed on that policy.
 */
class UpdateFirewallPolicyRequest extends FormRequest
{
    public function authorize(): bool
    {
        if (! $this->user()->can('manageFirewall', $this->route('server'))) {
            return false;
        }

        $policy = $this->route('firewallPolicy');

        if ($policy instanceof FirewallPolicy && ! $policy->clients_can_disable) {
            throw RefusedException::forbidden('policy_locked', __('This firewall policy can’t be turned off.'));
        }

        return true;
    }

    public function rules(): array
    {
        return [
            'is_enabled' => ['required', 'boolean'],
        ];
    }
}
