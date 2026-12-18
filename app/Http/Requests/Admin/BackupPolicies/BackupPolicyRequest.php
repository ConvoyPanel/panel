<?php

namespace App\Http\Requests\Admin\BackupPolicies;

use App\Enums\Server\BackupCompressionType;
use App\Enums\Server\BackupMode;
use App\Http\Requests\BaseApiRequest;
use App\Http\Requests\Concerns\ValidatesBackupCadence;
use App\Rules\NoBidiControls;
use App\Support\NodeTags;
use Illuminate\Validation\Rules\Enum;

/**
 * Creating a policy takes all of it. Updating takes any part, so the switch on
 * a row can send `is_enabled` alone.
 */
class BackupPolicyRequest extends BaseApiRequest
{
    use ValidatesBackupCadence;

    public function rules(): array
    {
        $creating = $this->isMethod('POST');
        $presence = $creating ? 'required' : 'sometimes';

        return [
            'name' => [$presence, 'string', 'min:1', 'max:40', new NoBidiControls],
            ...$this->cadenceRules(required: $creating),
            'keep' => [$presence, 'integer', 'min:1', 'max:1000'],
            'mode' => [$presence, new Enum(BackupMode::class)],
            'compression_type' => [$presence, new Enum(BackupCompressionType::class)],
            'applies_to_all_nodes' => [$presence, 'boolean'],
            'node_tags' => ['exclude_unless:applies_to_all_nodes,false,0', 'required', 'array', 'min:1', 'max:'.NodeTags::MAX_COUNT],
            'node_tags.*' => NodeTags::rules('node_tags')['node_tags.*'],
            'clients_can_change' => ['sometimes', 'boolean'],
            'clients_can_disable' => ['sometimes', 'boolean'],
            'is_enabled' => ['sometimes', 'boolean'],
        ];
    }

    protected function prepareForValidation(): void
    {
        parent::prepareForValidation();

        if ($this->has('node_tags')) {
            $this->merge(['node_tags' => NodeTags::normalize($this->input('node_tags'))]);
        }
    }

    /**
     * The policy columns this request sets, cadence included. A panel-wide
     * policy keeps no tags.
     *
     * @return array<string, mixed>
     */
    public function attributesForPolicy(): array
    {
        return [
            ...$this->safe()->only([
                'name',
                'keep',
                'mode',
                'compression_type',
                'applies_to_all_nodes',
                'clients_can_change',
                'clients_can_disable',
                'is_enabled',
            ]),
            ...($this->has('applies_to_all_nodes') ? ['node_tags' => $this->validated('node_tags', [])] : []),
            ...($this->hasCadence() ? $this->cadence()->toAttributes() : []),
        ];
    }
}
