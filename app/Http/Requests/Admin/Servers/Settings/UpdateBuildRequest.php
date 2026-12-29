<?php

namespace App\Http\Requests\Admin\Servers\Settings;

use App\Data\Server\ServerLimitsData;
use App\Http\Requests\BaseApiRequest;
use App\Models\Address;
use App\Models\NetworkInterface;
use App\Models\Node;
use App\Models\Server;
use App\Models\ServerPreset;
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
    /** What a preset can change about a server that's there. The rest of it is about creating one. */
    private const PLAN = [
        'limits.cpu', 'limits.memory', 'limits.disk', 'limits.bandwidth', 'limits.speed_limit',
        'limits.backups.count', 'limits.backups.size',
    ];

    /**
     * Fills in what the request leaves out: from the preset, and then the three the capacity
     * checks below read whether or not they were sent, from the server.
     */
    protected function prepareForValidation(): void
    {
        parent::prepareForValidation();

        $this->validateFirst([
            'server_preset_uuid' => 'nullable|uuid',
            'limits' => 'sometimes|array',
            'limits.backups' => 'sometimes|array',
        ]);

        $server = $this->parameter('server', Server::class);
        $preset = ServerPreset::query()->where('uuid', $this->input('server_preset_uuid'))->first();
        $input = $this->all();

        $fill = [
            'limits.cpu' => $server->cpu,
            'limits.memory' => $server->memory,
            'limits.disk' => $server->disk,
            ...Arr::only($preset?->fields() ?? [], self::PLAN),
        ];

        foreach ($fill as $key => $value) {
            if (! Arr::has($input, $key)) {
                Arr::set($input, $key, $value);
            }
        }

        $this->replace($input);
    }

    public function rules(): array
    {
        $server = $this->parameter('server', Server::class);
        $rules = Server::getRulesForUpdate($server);
        $optional = $this->requiredToOptional(Arr::only($rules, [
            'cpu', 'memory', 'disk', 'backup_count_limit', 'backup_size_limit',
        ]));

        return [
            // A preset fills in the limits the request leaves out.
            'server_preset_uuid' => ['sometimes', 'nullable', 'string', 'exists:server_presets,uuid'],
            'limits' => 'sometimes|array',
            'limits.cpu' => $optional['cpu'],
            'limits.memory' => $optional['memory'],
            'limits.disk' => $optional['disk'],
            // Its rule says "present" rather than "required".
            'limits.bandwidth' => 'sometimes|integer|min:-1',
            // Persistent NIC speed cap (bytes/s, null = unlimited).
            'limits.speed_limit' => $rules['speed_limit'],
            'limits.backups' => 'sometimes|array',
            'limits.backups.count' => $optional['backup_count_limit'],
            'limits.backups.size' => $optional['backup_size_limit'],
            'limits.network_interface_id' => [
                'nullable',
                'integer',
                'exists:network_interfaces,id',
                new NetworkInterfaceBelongsToNode($server->node_id),
                new NetworkInterfaceExistsOnNode($server->network_interface_id),
            ],
            'limits.vlan_tag' => $rules['vlan_tag'],
            'limits.addresses' => 'sometimes|nullable|array',
            'limits.addresses.*' => 'integer|exists:addresses,id',
            'bandwidth_usage' => $rules['bandwidth_usage'],
            // The day of the month the quota starts over; 29 to 31 fall on the last day of a
            // shorter month.
            'bandwidth_reset_day' => 'sometimes|integer|min:1|max:31',
            // The server's own overage penalty (null = inherit node/global).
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
            function (Validator $validator): void {
                // These look records up by the ids sent, so they wait for those to be valid.
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $server = $this->parameter('server', Server::class);

                if ($this->has('limits.addresses')) {
                    $addresses = Address::whereIn('id', $this->input('limits.addresses') ?? [])->get();

                    foreach ($addresses as $address) {
                        if ($address->server_id !== null && $address->server_id !== $server->id) {
                            $validator->errors()->add(
                                'limits.addresses',
                                __('One or more of the selected addresses are already in use'),
                            );
                            break;
                        }
                    }
                }

                // Checked here rather than as a rule on `limits.vlan_tag`: the tag can
                // stay untouched while the interface moves under it, which
                // still has to be caught.
                $vlanTag = $this->has('limits.vlan_tag') ? $this->input('limits.vlan_tag') : $server->vlan_tag;
                if (filled($vlanTag)) {
                    $rule = new VlanIsDeclaredOnInterface(
                        $this->input('limits.network_interface_id', $server->network_interface_id),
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
                        $validator->errors()->add('limits.vlan_tag', $message);
                    }
                }

                // A pool kept to one VLAN doesn't carry the server's addresses onto another.
                // Only asked when the server's network changes, and not when the request
                // replaces its addresses as well.
                $interfaceId = $this->input('limits.network_interface_id', $server->network_interface_id);
                $movesNetwork = (int) $interfaceId !== (int) $server->network_interface_id
                    || (int) $vlanTag !== (int) $server->vlan_tag;
                $interface = filled($interfaceId) ? NetworkInterface::find($interfaceId) : null;

                if ($movesNetwork && $interface !== null && ! $this->has('limits.addresses')) {
                    $moved = (clone $server)->forceFill(['vlan_tag' => filled($vlanTag) ? (int) $vlanTag : null]);
                    $stranded = app(AddressReachabilityService::class)->unreachableGroupsFor($moved, $interface);

                    if ($stranded->isNotEmpty()) {
                        $validator->errors()->add('limits.vlan_tag', trans_choice(
                            "The server's addresses come from :pools, which isn't on this network interface and VLAN.|The server's addresses come from :pools, which aren't on this network interface and VLAN.",
                            $stranded->count(),
                            ['pools' => NameList::join($stranded->pluck('name'))],
                        ));
                    }
                }

                $node = Node::findOrFail($server->node_id)->load('servers');

                // Only an increase needs room, the same as the vCPUs and the disk below: on a node
                // that is already over its limit, every other change would be refused too.
                $memory = intval($this->input('limits.memory'));
                if ($memory !== $server->memory && $memory < self::MINIMUM_MEMORY) {
                    $validator->errors()->add('limits.memory', __('A server needs at least 128 MiB of memory.'));
                } elseif ($memory > $server->memory
                    && $node->memory_allocated - $server->memory + $memory > $node->memoryCeiling()) {
                    $validator->errors()->add('limits.memory', __('The node has handed out all the memory its overallocation allows.'));
                }

                $cpu = intval($this->input('limits.cpu'));
                $cpuCeiling = $node->cpuCeiling();
                if ($cpu > $server->cpu && $cpu > $node->cpu_count) {
                    // Proxmox takes the number, and then refuses to start the guest.
                    $validator->errors()->add('limits.cpu', HasSufficientCPU::tooManyFor($node));
                } elseif ($cpuCeiling !== null && $cpu > $server->cpu
                    && $node->cpu_allocated - $server->cpu + $cpu > $cpuCeiling) {
                    $validator->errors()->add('limits.cpu', __('The node has handed out all the vCPUs its overallocation allows.'));
                }

                // Disk space is a storage's, not the node's: only the growth needs room, on the
                // storage the primary disk lives on.
                $disk = intval($this->input('limits.disk'));
                if ($disk < $server->disk) {
                    $validator->errors()->add('limits.disk', __("A disk can't be shrunk."));
                } elseif ($disk > $server->disk && ! WholeGibibytes::matches($disk)) {
                    // An imported disk can have any size, and keeps it until it grows.
                    $validator->errors()->add('limits.disk', WholeGibibytes::message());
                } elseif ($disk > $server->disk && $server->isMovingDisk()) {
                    $validator->errors()->add('limits.disk', __('Wait for the disk to finish moving before resizing it.'));
                } elseif ($disk > $server->disk) {
                    $error = app(StorageCapacityService::class)->rejects($node, $server->storage, $disk - $server->disk);

                    if ($error !== null) {
                        $validator->errors()->add('limits.disk', $error);
                    }
                }
            },
        ];
    }

    /**
     * What changes, by the server's columns.
     *
     * @return array<string, mixed>
     */
    public function attributesForServer(): array
    {
        $validated = $this->validated();
        $attributes = Arr::except($validated, ['limits', 'server_preset_uuid']);

        foreach (ServerLimitsData::COLUMNS as $name => $column) {
            if (Arr::has($validated, "limits.{$name}")) {
                $attributes[$column] = Arr::get($validated, "limits.{$name}");
            }
        }

        return $attributes;
    }
}
