<?php

namespace App\Http\Requests\Admin\Servers;

use App\Data\Server\Placement\ServerPlacementData;
use App\Enums\Network\AddressState;
use App\Enums\Node\Storage\StorageContentType;
use App\Enums\Server\PlacementProblem;
use App\Http\Requests\BaseApiRequest;
use App\Models\Address;
use App\Models\ImageDefinition;
use App\Models\Server;
use App\Models\ServerPreset;
use App\Rules\HasSufficientAddresses;
use App\Rules\HasSufficientCPU;
use App\Rules\HasSufficientDiskSpace;
use App\Rules\HasSufficientMemory;
use App\Rules\Hostname;
use App\Rules\ImageFitsStorage;
use App\Rules\ImageIsAvailable;
use App\Rules\NetworkInterfaceBelongsToNode;
use App\Rules\NetworkInterfaceExistsOnNode;
use App\Rules\NoBidiControls;
use App\Rules\NodeAcceptsServers;
use App\Rules\OwnerIsNotAGuest;
use App\Rules\OwnerIsNotSuspended;
use App\Rules\Password;
use App\Rules\ProvisionersCanRunOn;
use App\Rules\SshPublicKey;
use App\Rules\StorageAllows;
use App\Rules\StorageBelongsToNode;
use App\Rules\VlanIsDeclaredOnInterface;
use App\Rules\VMIDIsAvailable;
use App\Rules\WholeGibibytes;
use App\Rules\WindowsPassword;
use App\Services\Addresses\AddressAvailabilityService;
use App\Services\Addresses\AddressReachabilityService;
use App\Services\Images\OsProfiles;
use App\Services\Nodes\UnmanagedGuestService;
use App\Services\Servers\ServerPlacementResolver;
use App\Support\NodeTags;
use App\Support\Provisioners\ProvisionerFieldRules;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreServerRequest extends BaseApiRequest
{
    private const MIB = 1024 * 1024;

    private const GIB = 1024 * 1024 * 1024;

    /** Bytes per MB, decimal, the unit the preset form stores a speed limit in. */
    private const MB = 1_000_000;

    /** What the panel picked for the parts of the placement the request left out. */
    private ?ServerPlacementData $placement = null;

    public function rules(
        AddressAvailabilityService $addressAvailabilityService,
        AddressReachabilityService $reachability,
        UnmanagedGuestService $unmanagedGuests,
    ): array {
        $rules = Server::getRules();

        return [
            // Basic server information
            'name' => [...$rules['name'], new NoBidiControls],
            'external_id' => $rules['external_id'],
            // The server's own tags, which policies can cover. Not `node_tags`, which choose its node.
            ...NodeTags::rules(),

            // A preset fills in whatever the request leaves out. See applyPreset().
            'server_preset_uuid' => ['sometimes', 'nullable', 'string', 'exists:server_presets,uuid'],

            // Placement. Either name the node (storage and network are then optional), or send
            // `node_tags` and let ServerPlacementResolver pick all three from the nodes carrying
            // every one of them. An empty list means any node. What it couldn't settle is
            // reported by after().
            ...NodeTags::rules('node_tags'),
            'node_tags' => [
                'sometimes',
                'array',
                'max:'.NodeTags::MAX_COUNT,
            ],
            'node_id' => [...$this->unlessPlaced($rules['node_id']), new NodeAcceptsServers],
            'storage_id' => [
                ...$this->unlessPlaced($rules['storage_id']),
                new StorageAllows(StorageContentType::KVM),
                new StorageBelongsToNode($this->input('node_id')),
            ],
            'user_id' => [...$rules['user_id'], new OwnerIsNotAGuest, new OwnerIsNotSuspended],
            'vmid' => ['nullable', 'integer', 'min:100', 'max:999999999', new VMIDIsAvailable($this->input('node_id'))],
            'hostname' => [...$rules['hostname'], new NoBidiControls, new Hostname],

            // Resource limits
            'limits' => 'required|array',
            'limits.cpu' => [...$rules['cpu'], new HasSufficientCPU],
            'limits.memory' => [...$rules['memory'], new HasSufficientMemory],
            'limits.disk' => [...$rules['disk'], new WholeGibibytes, new HasSufficientDiskSpace],
            'limits.bandwidth' => $rules['bandwidth_limit'],
            // Persistent NIC speed cap in bytes/s (null = unlimited).
            'limits.speed_limit' => $rules['speed_limit'],

            // Optional secondary/data disks, each on its own storage. The
            // primary/OS disk stays `storage_id` + `limits.disk`; these are
            // allocated post-clone (see AllocationService::syncDisks). Capacity
            // is checked in aggregate by the HasSufficientDiskSpace rule above.
            'limits.disks' => 'sometimes|array',
            'limits.disks.*.storage_id' => [
                'required',
                'integer',
                'exists:storages,id',
                new StorageAllows(StorageContentType::KVM),
                new StorageBelongsToNode($this->input('node_id')),
            ],
            'limits.disks.*.size' => ['bail', 'required', new WholeGibibytes, 'integer'],

            // Backup limits
            'limits.backups' => 'required|array',
            'limits.backups.count' => $rules['backup_count_limit'],
            'limits.backups.size' => $rules['backup_size_limit'],

            // IP addresses
            'limits.network_interface_id' => [
                Rule::requiredIf(fn () => $this->placement === null),
                'integer',
                'exists:network_interfaces,id',
                new NetworkInterfaceBelongsToNode($this->input('node_id')),
                new NetworkInterfaceExistsOnNode,
                // The network's still open when only its VLANs have the addresses.
                ...($this->placement?->problem === PlacementProblem::NETWORK_NOT_CHOSEN
                    ? []
                    : [new HasSufficientAddresses($addressAvailabilityService)]),
            ],
            'limits.vlan_tag' => [
                'nullable',
                'integer',
                'min:1',
                'max:4094',
                new VlanIsDeclaredOnInterface($this->input('limits.network_interface_id')),
            ],
            'limits.addresses_ipv4_count' => 'nullable|integer|min:0|max:100',
            'limits.addresses_ipv6_count' => 'nullable|integer|min:0|max:100',
            // Explicit address ids are optional. With no ids and both counts
            // at zero, ServerCreationService deliberately creates an
            // addressless server; positive counts use automatic allocation.
            'limits.addresses' => 'sometimes|array',
            'limits.addresses.*' => [
                'integer',
                function ($attribute, $value, $fail) use ($reachability, $unmanagedGuests) {
                    $address = Address::with('addressBlock')->find($value);

                    if (! $address) {
                        $fail(__('The address with ID :value could not be found.', ['value' => $value]));

                        return;
                    }

                    if ($address->server_id) {
                        $fail(__('The address with ID :value is already allocated to another server.', ['value' => $value]));
                    } elseif ($address->state !== AddressState::Available) {
                        // Assigning skips anything that isn't free, so the
                        // server would be created without it.
                        $fail(__(':ip is reserved.', ['ip' => $address->ip]));
                    } elseif (($guest = $unmanagedGuests->userOf($address)) !== null) {
                        $fail($guest->addressRefusal($address));
                    }

                    $networkInterfaceId = (int) $this->input('limits.network_interface_id');
                    $vlanTag = $this->input('limits.vlan_tag');

                    if (! $reachability->isReachableVia($address, $networkInterfaceId, $vlanTag === null ? null : (int) $vlanTag)) {
                        $fail(__(":ip isn't in a pool on the selected network interface and VLAN.", ['ip' => $address->ip]));
                    }
                },
            ],

            // Server creation options
            'deferred_os_selection' => 'required|boolean',
            // Either a password or SSH keys gets an installed server a way in.
            'account_password' => [
                'nullable',
                Rule::requiredIf(fn () => ! $this->input('deferred_os_selection')
                    && empty($this->input('ssh_keys'))),
                ...Password::rules(),
                ...($this->installsWindows() ? [new WindowsPassword] : []),
            ],
            'image_uuid' => [
                'nullable',
                Rule::requiredIf(fn () => ! $this->input('deferred_os_selection')),
                'string',
                'exists:image_definitions,uuid',
                new ImageIsAvailable,
                new ImageFitsStorage,
                new ProvisionersCanRunOn,
            ],
            ...ProvisionerFieldRules::for($this->imageDefinition()),
            'should_start_on_completion' => 'required|boolean',

            // Public keys for the guest's default user, written through cloud-init with the
            // install. One key per entry.
            'ssh_keys' => ['sometimes', 'nullable', 'array', 'max:50'],
            'ssh_keys.*' => ['required', 'string', 'max:16384', new SshPublicKey],
        ];
    }

    public function attributes(): array
    {
        return ProvisionerFieldRules::attributes($this->imageDefinition());
    }

    public function messages(): array
    {
        return [
            'provisioner_fields.*.regex' => __('The :attribute field cannot contain line breaks.'),
        ];
    }

    private ?ImageDefinition $image = null;

    private function installsWindows(): bool
    {
        $ostype = $this->imageDefinition()?->ostype;

        return is_string($ostype) && OsProfiles::isWindows($ostype);
    }

    /**
     * The image the server is built from, unless the owner picks the OS later.
     */
    private function imageDefinition(): ?ImageDefinition
    {
        $uuid = $this->input('image_uuid');

        if ($this->boolean('deferred_os_selection') || ! is_string($uuid) || blank($uuid)) {
            return null;
        }

        return $this->image ??= ImageDefinition::with('provisioners')->where('uuid', $uuid)->first();
    }

    /**
     * What the panel couldn't pick, reported on the field that would settle it.
     *
     * @return list<\Closure>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($this->placement?->message === null) {
                    return;
                }

                $field = match (true) {
                    $this->placement->nodeId === null => 'node_tags',
                    $this->placement->problem === PlacementProblem::NO_STORAGE => 'storage_id',
                    $this->placement->problem === PlacementProblem::NETWORK_NOT_CHOSEN => 'limits.vlan_tag',
                    default => 'limits.network_interface_id',
                };

                if (! $validator->errors()->has($field)) {
                    $validator->errors()->add($field, $this->placement->message);
                }
            },
        ];
    }

    /**
     * A rule that is required unless the panel looked for a placement: what it found is filled in
     * by prepareForValidation(), and what it didn't is reported by after().
     *
     * @param  list<mixed>  $rule
     * @return list<mixed>
     */
    private function unlessPlaced(array $rule): array
    {
        return array_map(
            fn ($part) => $part === 'required' ? Rule::requiredIf(fn () => $this->placement === null) : $part,
            $rule,
        );
    }

    protected function prepareForValidation(): void
    {
        parent::prepareForValidation();

        $this->validateFirst([
            'server_preset_uuid' => 'nullable|uuid',
            'node_id' => 'nullable|integer',
            'storage_id' => 'nullable|integer',
            'image_uuid' => 'nullable|uuid',
            'limits' => 'nullable|array',
            'limits.network_interface_id' => 'nullable|integer',
            'limits.disks' => 'nullable|array',
            'limits.disks.*' => 'array',
            'limits.disks.*.storage_id' => 'nullable|integer',
        ]);

        foreach (['tags', 'node_tags'] as $key) {
            if ($this->has($key)) {
                $this->merge([$key => NodeTags::normalize($this->input($key))]);
            }
        }

        $this->applyPreset();
        $this->resolvePlacement();

        $toMerge = [];

        if ($this->input('limits.addresses_ipv4_count', 0) > 0 || $this->input('limits.addresses_ipv6_count', 0) > 0) {
            $limits = $this->input('limits', []);
            $limits['addresses'] = [];
            $toMerge['limits'] = $limits;
        }

        if ($this->boolean('deferred_os_selection')) {
            $toMerge['should_start_on_completion'] = false;
            $toMerge['account_password'] = null;
            $toMerge['image_uuid'] = null;
            $toMerge['provisioner_fields'] = null;
        }

        if (! empty($toMerge)) {
            $this->merge($toMerge);
        }
    }

    /**
     * Fill in what the request left out from a saved preset.
     *
     * A preset is the admin create form's saved answers, so it is stored in that form's units
     * (MiB for memory, disk, bandwidth and backups, GiB for extra disks, MB/s for the speed
     * cap). They are converted to the bytes this endpoint takes here. Anything the request does
     * send wins, so a preset can be applied and then adjusted.
     */
    private function applyPreset(): void
    {
        $uuid = $this->input('server_preset_uuid');
        $preset = is_string($uuid) ? ServerPreset::query()->where('uuid', $uuid)->first() : null;

        if ($preset === null) {
            return;
        }

        $settings = $preset->settings ?? [];
        $input = $this->all();
        $bytes = fn (mixed $mib) => match (true) {
            ! is_numeric($mib) => null,
            (int) $mib === -1 => -1,
            default => (int) $mib * self::MIB,
        };

        $fill = [
            'node_id' => $settings['node_id'] ?? null,
            // Only when the request names no node of its own, which would leave the tags unread.
            'node_tags' => Arr::has($input, 'node_id') ? null : ($settings['node_tags'] ?? null),
            'tags' => $settings['tags'] ?? null,
            'storage_id' => $settings['storage_id'] ?? null,
            'limits.cpu' => $settings['cpu'] ?? null,
            'limits.memory' => $bytes($settings['memory'] ?? null),
            'limits.disk' => $bytes($settings['disk'] ?? null),
            'limits.bandwidth' => $bytes($settings['bandwidth'] ?? null),
            'limits.backups.count' => $settings['backup_count'] ?? null,
            'limits.backups.size' => $bytes($settings['backup_size'] ?? null),
            'limits.network_interface_id' => $settings['network_interface_id'] ?? null,
            'limits.vlan_tag' => $settings['vlan_tag'] ?? null,
            'limits.addresses_ipv4_count' => $settings['addresses_ipv4_count'] ?? null,
            'limits.addresses_ipv6_count' => $settings['addresses_ipv6_count'] ?? null,
            'deferred_os_selection' => $settings['deferred_os_selection'] ?? null,
            'image_uuid' => $settings['image_uuid'] ?? null,
            'should_start_on_completion' => $settings['should_start_on_completion'] ?? null,
        ];

        if (isset($settings['speed_limit'])) {
            $fill['limits.speed_limit'] = (float) $settings['speed_limit'] === -1.0
                ? null
                : (int) round($settings['speed_limit'] * self::MB);
        }

        if (! empty($settings['disks'])) {
            $fill['limits.disks'] = array_map(fn (array $disk) => [
                'storage_id' => $disk['storage_id'],
                'size' => (int) round($disk['size'] * self::GIB),
            ], $settings['disks']);
        }

        // A node chosen in the request makes the preset's storage and bridge meaningless:
        // they are ids on the preset's node.
        if (Arr::has($input, 'node_id') && Arr::get($input, 'node_id') !== ($settings['node_id'] ?? null)) {
            unset($fill['storage_id'], $fill['limits.network_interface_id'], $fill['limits.vlan_tag'], $fill['limits.disks']);
        }

        // Likewise tags: the preset's node may not carry them.
        if (is_array(Arr::get($input, 'node_tags')) && ! Arr::has($input, 'node_id')) {
            unset($fill['node_id'], $fill['storage_id'], $fill['limits.network_interface_id'], $fill['limits.vlan_tag'], $fill['limits.disks']);
        }

        foreach ($fill as $key => $value) {
            if ($value !== null && ! Arr::has($input, $key)) {
                Arr::set($input, $key, $value);
            }
        }

        $this->replace($input);
    }

    /**
     * Pick a node, storage and network for whatever the request did not name.
     *
     * Runs before validation so the picked ids are checked by the same rules as hand-picked
     * ones. Inputs that are not even numbers are left for those rules to reject.
     *
     * A null `limits.vlan_tag` next to a named bridge is that bridge's own network. On its own it
     * says nothing, like one left out.
     */
    private function resolvePlacement(): void
    {
        $input = $this->all();
        $tags = Arr::get($input, 'node_tags');
        $nodeId = Arr::get($input, 'node_id');
        $storageId = Arr::get($input, 'storage_id');
        $interfaceId = Arr::get($input, 'limits.network_interface_id');
        $vlanTag = Arr::get($input, 'limits.vlan_tag');

        $namesNetwork = filled($interfaceId) && Arr::has($input, 'limits.vlan_tag');
        $wantsNode = blank($nodeId) && is_array($tags) && array_filter($tags, 'is_string') === $tags;
        $wantsParts = is_numeric($nodeId) && (blank($storageId) || ! $namesNetwork);

        // Without a disk size there is nothing to size a storage against; the request fails
        // validation either way, so the rules report what is missing.
        if ((! $wantsNode && ! $wantsParts) || ! is_numeric(Arr::get($input, 'limits.disk'))) {
            return;
        }

        $int = fn (mixed $value) => is_numeric($value) ? (int) $value : null;

        $placement = app(ServerPlacementResolver::class)->resolve(
            tags: $wantsNode ? array_values($tags) : null,
            nodeId: $int($nodeId),
            storageId: $int($storageId),
            networkInterfaceId: $int($interfaceId),
            cpu: (int) $int(Arr::get($input, 'limits.cpu')),
            memory: (int) $int(Arr::get($input, 'limits.memory')),
            disk: (int) $int(Arr::get($input, 'limits.disk')),
            ipv4Count: (int) $int(Arr::get($input, 'limits.addresses_ipv4_count')),
            ipv6Count: (int) $int(Arr::get($input, 'limits.addresses_ipv6_count')),
            vlanTag: $int($vlanTag),
            keepsToBridge: $namesNetwork,
        );

        // A part named by the request is checked by its own rules, which say more about it.
        if ($placement->nodeId === null && $wantsParts
            || $placement->problem === PlacementProblem::NO_STORAGE && filled($storageId)
            || $placement->problem !== null && $namesNetwork && $placement->problem !== PlacementProblem::NO_STORAGE) {
            $placement->problem = null;
            $placement->message = null;
        }

        $this->placement = $placement;

        $found = [
            'node_id' => $placement->nodeId,
            'storage_id' => $placement->storageId,
            'limits.network_interface_id' => $placement->network?->networkInterfaceId,
            'limits.vlan_tag' => $vlanTag ?? $placement->network?->vlanTag,
        ];

        foreach (array_filter($found, fn (mixed $value) => $value !== null) as $key => $value) {
            Arr::set($input, $key, $value);
        }

        $this->replace($input);
    }
}
