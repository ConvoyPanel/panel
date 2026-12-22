<?php

namespace App\Rules;

use App\Models\NetworkInterface;
use App\Models\Vlan;
use App\Services\Nodes\BridgeSyncService;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A server may only be put on a VLAN that has been declared on its bridge, and
 * that the bridge lets through.
 *
 * The bridge's VLAN settings are read from Proxmox first, so a bridge changed
 * there since the Network page was last opened is checked as it is now.
 *
 * The bridge's own default tag is deliberately *not* held to this — it is a
 * plain column on `network_interfaces` and can name a tag nobody declared, which
 * is what still produces "undeclared" VLANs in the topology view.
 */
class VlanIsDeclaredOnInterface implements ValidationRule
{
    public function __construct(protected ?int $networkInterfaceId) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (blank($value)) {
            return;
        }

        $interface = $this->networkInterfaceId
            ? NetworkInterface::find($this->networkInterfaceId)
            : null;

        if (! $interface) {
            $fail(__('A network interface must be selected before assigning a VLAN.'));

            return;
        }

        $bridge = app(BridgeSyncService::class)->refresh($interface);

        if (! $interface->is_vlan_aware) {
            $fail($bridge !== null
                ? __(':interface isn’t VLAN-aware in Proxmox, so a server on it can’t have a VLAN tag.', ['interface' => $interface->name])
                : __('The selected network interface must be VLAN-aware before assigning a VLAN tag.'));

            return;
        }

        if (! $interface->carriesVlan((int) $value)) {
            $fail(__(':interface only allows VLAN tags :tags in Proxmox.', ['interface' => $interface->name, 'tags' => $interface->allowedVlanTags()?->describe()]));

            return;
        }

        $declared = Vlan::query()
            ->where('network_interface_id', $interface->id)
            ->where('tag', $value)
            ->exists();

        if (! $declared) {
            $fail(__("VLAN :value has not been declared on :interface. Declare it on the node's Network page first.", ['value' => $value, 'interface' => $interface->name]));
        }
    }
}
