<?php

namespace App\Http\Requests\Admin\Nodes\NetworkInterfaces;

use App\Data\Node\Network\NodeBridgeData;
use App\Http\Requests\BaseApiRequest;
use App\Models\NetworkInterface;
use App\Models\Node;
use App\Rules\NoBidiControls;
use App\Services\Nodes\BridgeSyncService;
use App\Support\VlanTagSet;
use Illuminate\Support\Arr;
use Illuminate\Validation\Validator;

class NetworkInterfaceRequest extends BaseApiRequest
{
    private bool $hasLookedUpBridge = false;

    private ?NodeBridgeData $bridge = null;

    public function rules(): array
    {
        $rules = Arr::except(NetworkInterface::getRules(), ['node_id']);
        $rules['name'][] = new NoBidiControls;

        return $rules;
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $networkInterface = $this->existing();
                $name = $this->bridgeName();
                $isManagedNat = $networkInterface?->isManagedNat() ?? false;

                // A NAT network's name is its SDN vnet's, and the vnet is never VLAN-aware.
                if ($isManagedNat) {
                    if ($this->has('name') && $this->input('name') !== $networkInterface->name) {
                        $validator->errors()->add('name', __('A NAT network can’t be renamed.'));
                    }

                    if ($this->boolean('is_vlan_aware')) {
                        $validator->errors()->add('is_vlan_aware', __('A NAT network can’t be VLAN-aware.'));
                    }
                }

                if (! $isManagedNat && ! $this instanceof NatNetworkRequest && $this->boolean('is_isolated')) {
                    $validator->errors()->add('is_isolated', __('Only servers on a NAT network made in Convoy can be separated.'));
                }

                // Proxmox decides for a bridge it lists. Asking for the other
                // setting is refused, so the admin knows where to change it.
                $bridge = ($this->has('is_vlan_aware') || $this->filled('vlan_tag')) ? $this->bridge() : null;

                if (! $isManagedNat && $bridge !== null && $this->has('is_vlan_aware')
                    && $this->boolean('is_vlan_aware') !== $bridge->isVlanAware) {
                    $validator->errors()->add('is_vlan_aware', $bridge->isVlanAware
                        ? __(':name is VLAN-aware in Proxmox. Turn off VLAN aware for it in Proxmox, then try again.', ['name' => $name])
                        : __(':name isn’t VLAN-aware in Proxmox. Turn on VLAN aware for it in Proxmox, then try again.', ['name' => $name]));
                }

                if ($this->filled('vlan_tag') && ! $validator->errors()->has('is_vlan_aware')) {
                    $isVlanAware = $bridge->isVlanAware ?? $this->requestedVlanAware();
                    $allowed = $bridge?->allowedVlanTags;

                    if (! $isVlanAware) {
                        $validator->errors()->add('vlan_tag', $bridge !== null
                            ? __(':name isn’t VLAN-aware in Proxmox, so it can’t have a default VLAN tag.', ['name' => $name])
                            : __('The network interface must be marked VLAN-aware before assigning a VLAN tag.'));
                    } elseif ($allowed !== null && ! VlanTagSet::parse($allowed)->contains($this->integer('vlan_tag'))) {
                        $validator->errors()->add(
                            'vlan_tag',
                            __(':name only allows VLAN tags :tags in Proxmox.', ['name' => $name, 'tags' => VlanTagSet::parse($allowed)->describe()]),
                        );
                    }
                }

                $start = $this->integer('port_forward_start');
                $end = $this->integer('port_forward_end');

                if ($this->filled('port_forward_start') && $this->filled('port_forward_end') && $start <= $end) {
                    foreach (NetworkInterface::RESERVED_PORTS as [$from, $to]) {
                        if ($start <= $to && $end >= $from) {
                            $validator->errors()->add(
                                'port_forward_start',
                                $from === $to
                                    ? __('The range includes port :port, which the node uses itself.', ['port' => $from])
                                    : __('The range includes ports :from–:to, which the node uses itself.', ['from' => $from, 'to' => $to]),
                            );

                            break;
                        }
                    }
                }
            },
        ];
    }

    /**
     * The validated fields, with the VLAN settings Proxmox reports for a
     * bridge it lists in place of anything the request asked for.
     *
     * @return array<string, mixed>
     */
    public function interfaceAttributes(): array
    {
        // Changed through Proxmox, not with the other fields.
        $data = Arr::except($this->validated(), 'is_isolated');
        $bridge = $this->bridge();

        if ($bridge !== null) {
            $data['is_vlan_aware'] = $bridge->isVlanAware;
            $data['allowed_vlan_tags'] = $bridge->allowedVlanTags;
        } else {
            $data['is_vlan_aware'] = $this->requestedVlanAware();
        }

        return $data;
    }

    /**
     * Whether the VLAN settings come from Proxmox, which they do when the node
     * lists the bridge.
     */
    public function isSyncedFromProxmox(): bool
    {
        return $this->bridge() !== null;
    }

    /**
     * The bridge as the node reports it, read once per request. Null when the
     * node doesn't list it (or couldn't be read), which leaves the VLAN
     * settings to the admin.
     */
    private function bridge(): ?NodeBridgeData
    {
        if (! $this->hasLookedUpBridge) {
            $this->hasLookedUpBridge = true;

            $node = $this->route('node');
            $name = $this->bridgeName();

            $this->bridge = $node instanceof Node && $name !== ''
                ? app(BridgeSyncService::class)->find($node, $name)
                : null;
        }

        return $this->bridge;
    }

    private function requestedVlanAware(): bool
    {
        return $this->has('is_vlan_aware')
            ? $this->boolean('is_vlan_aware')
            : ($this->existing()->is_vlan_aware ?? false);
    }

    private function bridgeName(): string
    {
        return (string) ($this->input('name') ?? $this->existing()->name ?? '');
    }

    private function existing(): ?NetworkInterface
    {
        $networkInterface = $this->route('network_interface');

        return $networkInterface instanceof NetworkInterface ? $networkInterface : null;
    }
}
