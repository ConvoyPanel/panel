<?php

namespace App\Http\Requests\Client\Servers\BackupSchedules;

use App\Enums\Server\BackupCompressionType;
use App\Enums\Server\BackupMode;
use App\Http\Requests\BaseApiRequest;
use App\Http\Requests\Concerns\ValidatesBackupCadence;
use App\Models\BackupSchedule;
use App\Models\Server;
use App\Rules\NoBidiControls;
use App\Support\Backups\ServerBackupSchedules;
use Illuminate\Validation\Rules\Enum;
use Illuminate\Validation\Validator;

class StoreBackupScheduleRequest extends BaseApiRequest
{
    use ValidatesBackupCadence;

    public function authorize(): bool
    {
        return $this->user()->can('manageBackupSchedules', $this->parameter('server', Server::class));
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'min:1', 'max:40', new NoBidiControls],
            ...$this->cadenceRules(required: true),
            'keep' => ['required', 'integer', 'min:1', 'max:1000'],
            'mode' => ['required', new Enum(BackupMode::class)],
            'compression_type' => ['required', new Enum(BackupCompressionType::class)],
            'is_enabled' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * A schedule may only keep as many backups as the server has slots left
     * for, counting every other schedule at its full keep count. Otherwise the
     * schedules would fight over the limit and one of them would fail every run.
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty() || ! $this->claimsSlots()) {
                    return;
                }

                $keep = (int) ($this->input('keep') ?? $this->scheduleBeingChanged()?->keep);
                $free = (new ServerBackupSchedules($this->parameter('server', Server::class)))
                    ->free($this->scheduleBeingChanged());

                if ($free !== null && $keep > $free) {
                    $validator->errors()->add('keep', $free === 0
                        ? __('This server has no backup slots left to keep these in. Delete a backup or ask your provider for more.')
                        : trans_choice('This server has :count backup slot left to keep these in.|This server has :count backup slots left to keep these in.', $free));
                }
            },
        ];
    }

    protected function scheduleBeingChanged(): ?BackupSchedule
    {
        return null;
    }

    /** Whether the schedule this leaves behind takes slots it did not hold before. */
    protected function claimsSlots(): bool
    {
        return $this->boolean('is_enabled', true);
    }
}
