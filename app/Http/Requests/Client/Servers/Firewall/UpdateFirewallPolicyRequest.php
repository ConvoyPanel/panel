<?php

namespace App\Http\Requests\Client\Servers\Firewall;

use App\Models\FirewallPolicy;
use Illuminate\Foundation\Http\FormRequest;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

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
            throw new AccessDeniedHttpException(__('This firewall policy can’t be turned off.'));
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
