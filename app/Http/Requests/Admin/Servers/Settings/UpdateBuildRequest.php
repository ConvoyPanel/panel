<?php

namespace App\Http\Requests\Admin\Servers\Settings;

use App\Http\Requests\BaseApiRequest;
use App\Models\Address;
use App\Models\NetworkInterface;
use App\Models\Node;
use App\Models\Server;
use App\Rules\HasSufficientCPU;
use App\Rules\NetworkInterfaceBelongsToNode;
use App\Rules\NetworkInterfaceExistsOnNode;
use App\Rules\VlanIsDeclaredOnInterface;
use App\Rules\WholeGibibytes;
use App\Services\Addresses\AddressReachabilityService;
use App\Services\Nodes\StorageCapacityService;
use App\Support\NameList;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator as ValidatorFacade;
use Illuminate\Validation\Validator;

class UpdateBuildRequest extends BaseApiRequest
{
    /**
     * What the request leaves out keeps the server's value. Filled in here because the capacity
     * checks below read these three whether or not they were sent.
     */
    protected function prepareForValidation(): void
    {
        parent::prepareForValidation();

        $this->mergeIfMissing($this->parameter('server', Server::class)->only(['cpu', 'memory', 'disk']));
    }

    public function rules(): array
    {
        $server = $this->parameter('server', Server::class);
        $rules = Server::getRulesForUpdate($server);

        return [
            ...$this->requiredToOptional(Arr::only($rules, [
                'cpu', 'memory', 'disk', 'backup_count_limit', 'backup_size_limit',
            ])),
            // Its rule says "present" rather than "required".
            'bandwidth_limit' => 'sometimes|integer|min:-1',
            'network_interface_id' => [
                'nullable',
                'integer',
                'exists:network_interfaces,id',
                new NetworkInterfaceBelongsToNode($server->node_id),
                new NetworkInterfaceExistsOnNode($server->network_interface_id),
            ],
            'vlan_tag' => $rules['vlan_tag'],
            'address_ids' => 'sometimes|nullable|array',
            'address_ids.*' => 'integer|exists:addresses,id',
            // NOTE: a dead 'backup_limit' => $rules['backup_limit'] line was removed
            // here — that rule key never existed (the column is backup_count_limit),
            // so it emitted an undefined-key warning and mapped to a phantom column.
            'bandwidth_usage' => $rules['bandwidth_usage'],
            // The day of the month the quota starts over; 29 to 31 fall on the last day of a
            // shorter month.
            'bandwidth_reset_day' => 'sometimes|integer|min:1|max:31',
            // Persistent NIC speed cap (bytes/s, null = unlimited) and the
            // per-server overage-penalty override (null = inherit node/global).
            'speed_limit' => $rules['speed_limit'],
            'overage_penalty' => $rules['overage_penalty'],
            'overage_penalty.action' => $rules['overage_penalty.action'],
            'overage_penalty.rate' => $rules['overage_penalty.rate'],
        ];
    }

    /** Less than this doesn't boot any system Convoy installs. */
    private const MINIMUM_MEMORY = 128 * 1024 ** 2;

    public function after(): array
    {
        return [
            function (Validator $validator) {
                // These look records up by the ids sent, so they wait for those to be valid.
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $server = $this->parameter('server', Server::class);

                if ($this->has('address_ids')) {
                    $addresses = Address::whereIn('id', $this->input('address_ids') ?? [])->get();

                    foreach ($addresses as $address) {
                        if ($address->server_id !== null && $address->server_id !== $server->id) {
                            $validator->errors()->add(
                                'address_ids',
                                __('One or more of the selected addresses are already in use'),
                            );
                            break;
                        }
                    }
                }

                // Checked here rather than as a rule on `vlan_tag`: the tag can
                // stay untouched while the interface moves under it, which
                // still has to be caught.
                $vlanTag = $this->has('vlan_tag') ? $this->input('vlan_tag') : $server->vlan_tag;
                if (filled($vlanTag)) {
                    $rule = new VlanIsDeclaredOnInterface(
                        $this->input('network_interface_id', $server->network_interface_id),
                    );

                    // Run through a throwaway validator rather than calling validate() with a
                    // hand-rolled $fail: ValidationRule's callback has a shape (an optional
                    // second argument, a PotentiallyTranslatedString back) that a closure
                    // forwarding to the error bag does not have, and Laravel already owns an
                    // adapter that gets it right.
                    $vlanErrors = ValidatorFacade::make(
                        ['vlan_tag' => $vlanTag],
                        ['vlan_tag' => [$rule]],
                    )->errors()->get('vlan_tag');

                    foreach ($vlanErrors as $message) {
                        $validator->errors()->add('vlan_tag', $message);
                    }
                }

                // A pool kept to one VLAN doesn't carry the server's addresses onto another.
                // Only asked when the server's network changes, and not when the request
                // replaces its addresses as well.
                $interfaceId = $this->input('network_interface_id', $server->network_interface_id);
                $movesNetwork = (int) $interfaceId !== (int) $server->network_interface_id
                    || (int) $vlanTag !== (int) $server->vlan_tag;
                $interface = filled($interfaceId) ? NetworkInterface::find($interfaceId) : null;

                if ($movesNetwork && $interface !== null && ! $this->has('address_ids')) {
                    $moved = (clone $server)->forceFill(['vlan_tag' => filled($vlanTag) ? (int) $vlanTag : null]);
                    $stranded = app(AddressReachabilityService::class)->unreachableGroupsFor($moved, $interface);

                    if ($stranded->isNotEmpty()) {
                        $validator->errors()->add('vlan_tag', trans_choice(
                            "The server's addresses come from :pools, which isn't on this network interface and VLAN.|The server's addresses come from :pools, which aren't on this network interface and VLAN.",
                            $stranded->count(),
                            ['pools' => NameList::join($stranded->pluck('name'))],
                        ));
                    }
                }

                $node = Node::findOrFail($server->node_id)->load('servers');

                // Only an increase needs room, the same as the vCPUs and the disk below: on a node
                // that is already over its limit, every other change would be refused too.
                $memory = intval($this->input('memory'));
                if ($memory !== $server->memory && $memory < self::MINIMUM_MEMORY) {
                    $validator->errors()->add('memory', __('A server needs at least 128 MiB of memory.'));
                } elseif ($memory > $server->memory
                    && $node->memory_allocated - $server->memory + $memory > $node->memoryCeiling()) {
                    $validator->errors()->add('memory', __('The node has handed out all the memory its overallocation allows.'));
                }

                $cpu = intval($this->input('cpu'));
                $cpuCeiling = $node->cpuCeiling();
                if ($cpu > $server->cpu && $cpu > $node->cpu_count) {
                    // Proxmox takes the number, and then refuses to start the guest.
                    $validator->errors()->add('cpu', HasSufficientCPU::tooManyFor($node));
                } elseif ($cpuCeiling !== null && $cpu > $server->cpu
                    && $node->cpu_allocated - $server->cpu + $cpu > $cpuCeiling) {
                    $validator->errors()->add('cpu', __('The node has handed out all the vCPUs its overallocation allows.'));
                }

                // Disk space is a storage's, not the node's: only the growth needs room, on the
                // storage the primary disk lives on.
                $disk = intval($this->input('disk'));
                if ($disk < $server->disk) {
                    $validator->errors()->add('disk', __("A disk can't be shrunk."));
                } elseif ($disk > $server->disk && ! WholeGibibytes::matches($disk)) {
                    // An imported disk can have any size, and keeps it until it grows.
                    $validator->errors()->add('disk', WholeGibibytes::message());
                } elseif ($disk > $server->disk && $server->isMovingDisk()) {
                    $validator->errors()->add('disk', __('Wait for the disk to finish moving before resizing it.'));
                } elseif ($disk > $server->disk) {
                    $error = app(StorageCapacityService::class)->rejects($node, $server->storage, $disk - $server->disk);

                    if ($error !== null) {
                        $validator->errors()->add('disk', $error);
                    }
                }
            },
        ];
    }
}
