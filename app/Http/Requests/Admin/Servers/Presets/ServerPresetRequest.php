<?php

namespace App\Http\Requests\Admin\Servers\Presets;

use App\Enums\Node\Storage\StorageContentType;
use App\Http\Requests\BaseApiRequest;
use App\Models\ServerPreset;
use App\Rules\NetworkInterfaceBelongsToNode;
use App\Rules\NoBidiControls;
use App\Rules\StorageAllows;
use App\Rules\VlanIsDeclaredOnInterface;
use App\Rules\WholeGibibytes;
use App\Support\NodeTags;
use Illuminate\Validation\Rule;

class ServerPresetRequest extends BaseApiRequest
{
    private const MINIMUM_MEMORY = 128 * 1024 ** 2;

    public function rules(): array
    {
        $rules = $this->method() === 'PUT'
            ? ServerPreset::getRulesForUpdate($this->parameter('server_preset', ServerPreset::class))
            : ServerPreset::getRules();

        return [
            'name' => [...$rules['name'], new NoBidiControls],
            'description' => $rules['description'],
            'settings' => $rules['settings'],

            /*
             * A preset is partial by design: every setting is `nullable`, and
             * one that is absent simply leaves the create form's own default
             * alone. What is validated here is that the values which *are*
             * saved could actually be submitted — a preset that can only fail
             * at create time is worse than no preset.
             */
            'settings.node_id' => [
                'nullable',
                'integer',
                'exists:nodes,id',
                // Storage, bridge and extra disks are all node-scoped ids, so
                // saving one without its node would produce a preset that
                // points at nothing recognizable once applied.
                Rule::requiredIf(fn (): bool => $this->hasNodeScopedSettings() && blank($this->input('settings.node_tags'))),
            ],
            // Placement by tag, for when any node carrying them will do. A
            // preset names a node or tags, not both: the node's storage and
            // bridge would be ids on a node the tags might not pick.
            ...NodeTags::rules('settings.node_tags'),
            'settings.node_tags' => [
                'nullable',
                'array',
                'max:'.NodeTags::MAX_COUNT,
                'prohibited_unless:settings.node_id,null',
                Rule::prohibitedIf(fn (): bool => $this->hasNodeScopedSettings()),
            ],
            // The server's own tags, which policies can cover.
            ...NodeTags::rules('settings.tags'),
            'settings.tags' => ['nullable', 'array', 'max:'.NodeTags::MAX_COUNT],
            'settings.storage_id' => [
                'nullable',
                'integer',
                'exists:storages,id',
                new StorageAllows(StorageContentType::KVM),
            ],

            // The names and units of `limits` when creating a server.
            'settings.limits' => 'nullable|array',
            'settings.limits.cpu' => 'nullable|integer|min:1|max:100000',
            'settings.limits.memory' => ['nullable', 'integer', 'min:'.self::MINIMUM_MEMORY],
            'settings.limits.disk' => ['bail', 'nullable', 'integer', new WholeGibibytes],
            'settings.limits.bandwidth' => 'nullable|integer|min:-1',
            // Null is no limit. Left out, the preset doesn't say.
            'settings.limits.speed_limit' => 'nullable|integer|min:1000000',
            'settings.limits.backups' => 'nullable|array',
            'settings.limits.backups.count' => 'nullable|integer|min:-1',
            'settings.limits.backups.size' => 'nullable|integer|min:-1',

            'settings.limits.disks' => 'nullable|array',
            'settings.limits.disks.*.storage_id' => [
                'required',
                'integer',
                'exists:storages,id',
                new StorageAllows(StorageContentType::KVM),
            ],
            'settings.limits.disks.*.size' => ['bail', 'required', 'integer', new WholeGibibytes],

            'settings.limits.network_interface_id' => [
                'nullable',
                'integer',
                'exists:network_interfaces,id',
                new NetworkInterfaceBelongsToNode($this->integerOrNull('settings.node_id')),
            ],
            'settings.limits.vlan_tag' => [
                'nullable',
                'integer',
                'min:1',
                'max:4094',
                new VlanIsDeclaredOnInterface($this->integerOrNull('settings.limits.network_interface_id')),
            ],
            'settings.limits.addresses_ipv4_count' => 'nullable|integer|min:0|max:100',
            'settings.limits.addresses_ipv6_count' => 'nullable|integer|min:0|max:100',

            'settings.deferred_os_selection' => 'nullable|boolean',
            // No `ImageFitsStorage` / `ImageIsAvailable` here: both judge an
            // image against the storage and node a server is being built on,
            // and a preset is saved long before that build exists.
            'settings.image_uuid' => 'nullable|uuid|exists:image_definitions,uuid',
            'settings.image_group_uuid' => 'nullable|uuid|exists:image_groups,uuid',
            'settings.should_start_on_completion' => 'nullable|boolean',
        ];
    }

    protected function prepareForValidation(): void
    {
        parent::prepareForValidation();

        $this->validateFirst([
            'settings' => 'nullable|array',
            'settings.node_id' => 'nullable|integer',
            'settings.limits' => 'nullable|array',
            'settings.limits.network_interface_id' => 'nullable|integer',
        ]);

        foreach (['tags', 'node_tags'] as $key) {
            if ($this->has("settings.{$key}")) {
                $settings = $this->input('settings');
                $settings[$key] = NodeTags::normalize($settings[$key]);
                $this->merge(['settings' => $settings]);
            }
        }
    }

    public function messages(): array
    {
        return [
            'settings.node_tags.prohibited_unless' => __('A preset can name a node or node tags, not both.'),
            'settings.node_tags.prohibited' => __('A storage, network interface or extra disk belongs to one node. Name that node instead of node tags.'),
        ];
    }

    /**
     * Whether the payload carries any setting that is only meaningful on one
     * particular node.
     */
    private function hasNodeScopedSettings(): bool
    {
        return filled($this->input('settings.storage_id'))
            || filled($this->input('settings.limits.network_interface_id'))
            || filled($this->input('settings.limits.disks'));
    }

    private function integerOrNull(string $key): ?int
    {
        $value = $this->input($key);

        return filled($value) ? (int) $value : null;
    }

    /**
     * The validated payload without what was left blank: a preset says nothing about those, and
     * the shorter row is the one an admin can read in the database.
     */
    public function attributesForPreset(): array
    {
        $validated = $this->validated();
        $settings = $validated['settings'] ?? [];

        if (isset($settings['limits'])) {
            $settings['limits']['backups'] = $this->withoutBlanks($settings['limits']['backups'] ?? []);
            // Null is an answer about the speed: no limit.
            $settings['limits'] = $this->withoutBlanks($settings['limits'], ['speed_limit' => null]);
        }

        // An empty list of tags is one about the node: any will do.
        $validated['settings'] = $this->withoutBlanks($settings, ['node_tags' => []]);

        return $validated;
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>  $answers  blanks that say something, by their key
     * @return array<string, mixed>
     */
    private function withoutBlanks(array $values, array $answers = []): array
    {
        return array_filter(
            $values,
            fn (mixed $value, string $key): bool => ($value !== null && $value !== [])
                || (array_key_exists($key, $answers) && $answers[$key] === $value),
            ARRAY_FILTER_USE_BOTH,
        );
    }
}
