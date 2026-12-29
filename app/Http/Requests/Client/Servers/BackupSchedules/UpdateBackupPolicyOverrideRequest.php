<?php

namespace App\Http\Requests\Client\Servers\BackupSchedules;

use App\Exceptions\Http\RefusedException;
use App\Http\Requests\BaseApiRequest;
use App\Http\Requests\Concerns\ValidatesBackupCadence;
use App\Models\BackupPolicy;
use App\Models\Server;
use App\Support\Backups\ServerBackupSchedules;
use Illuminate\Validation\Validator;

/**
 * A client changing an admin policy on their own server: its timing and keep
 * count, or whether it runs at all. Each needs the admin to have allowed it on
 * this policy, whoever is asking.
 */
class UpdateBackupPolicyOverrideRequest extends BaseApiRequest
{
    use ValidatesBackupCadence;

    public function authorize(): bool
    {
        $policy = $this->policy();

        if (! $this->user()->can('manageBackupSchedules', $this->parameter('server', Server::class))) {
            return false;
        }

        if ($this->has('frequency') && ! $policy->clients_can_change) {
            throw RefusedException::forbidden('policy_schedule_locked', __('This backup policy’s schedule can’t be changed.'));
        }

        if ($this->has('is_enabled') && ! $policy->clients_can_disable) {
            throw RefusedException::forbidden('policy_locked', __('This backup policy can’t be turned off.'));
        }

        return true;
    }

    public function rules(): array
    {
        return [
            ...$this->cadenceRules(required: false),
            'keep' => ['required_with:frequency', 'integer', 'min:1', 'max:1000'],
            'is_enabled' => ['sometimes', 'boolean'],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $schedules = new ServerBackupSchedules($this->parameter('server', Server::class));
                $current = $schedules->policy($this->policy());
                $enabling = $this->boolean('is_enabled') && ! $current->isEnabled;
                $growing = $this->has('keep') && (int) $this->input('keep') > $current->keep;

                if (! $enabling && ! $growing) {
                    return;
                }

                $free = $schedules->free($this->policy());
                $keep = (int) ($this->input('keep') ?? $current->keep);

                if ($free !== null && $keep > $free) {
                    $validator->errors()->add('keep', $free === 0
                        ? __('This server has no backup slots left to keep these in. Delete a backup or ask your provider for more.')
                        : trans_choice('This server has :count backup slot left to keep these in.|This server has :count backup slots left to keep these in.', $free));
                }
            },
        ];
    }

    public function policy(): BackupPolicy
    {
        return $this->parameter('backupPolicy', BackupPolicy::class);
    }
}
