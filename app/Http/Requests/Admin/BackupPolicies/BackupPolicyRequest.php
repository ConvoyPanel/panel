<?php

namespace App\Http\Requests\Admin\BackupPolicies;

use App\Enums\Server\BackupCompressionType;
use App\Enums\Server\BackupMode;
use App\Http\Requests\BaseApiRequest;
use App\Http\Requests\Concerns\ValidatesBackupCadence;
use App\Http\Requests\Concerns\ValidatesPolicyTarget;
use App\Rules\NoBidiControls;
use Illuminate\Validation\Rules\Enum;

/**
 * Creating a policy takes all of it. Updating takes any part, so the switch on
 * a row can send `is_enabled` alone.
 */
class BackupPolicyRequest extends BaseApiRequest
{
    use ValidatesBackupCadence, ValidatesPolicyTarget;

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
            ...$this->targetRules($presence),
            'clients_can_change' => ['sometimes', 'boolean'],
            'clients_can_disable' => ['sometimes', 'boolean'],
            'is_enabled' => ['sometimes', 'boolean'],
        ];
    }

    protected function prepareForValidation(): void
    {
        parent::prepareForValidation();

        $this->normalizeTarget();
    }

    /**
     * The policy columns this request sets, cadence included.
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
                'clients_can_change',
                'clients_can_disable',
                'is_enabled',
            ]),
            ...$this->targetAttributes(),
            ...($this->hasCadence() ? $this->cadence()->toAttributes() : []),
        ];
    }
}
