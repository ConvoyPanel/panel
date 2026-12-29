<?php

namespace App\Http\Requests\Client\Servers\BackupSchedules;

use App\Models\BackupSchedule;

/**
 * Changes some of a schedule: the whole of it from the edit dialog, or only
 * `is_enabled` from the switch on its row.
 */
class UpdateBackupScheduleRequest extends StoreBackupScheduleRequest
{
    public function rules(): array
    {
        return collect(parent::rules())
            ->map(fn (array $rules, string $field): array => match ($field) {
                'frequency', 'time', 'weekdays', 'weekdays.*', 'day_of_month' => $rules,
                default => ['sometimes', ...array_values(array_filter($rules, fn ($rule): bool => $rule !== 'required'))],
            })
            ->merge($this->cadenceRules(required: false))
            ->all();
    }

    protected function scheduleBeingChanged(): ?BackupSchedule
    {
        return $this->parameter('backupSchedule', BackupSchedule::class);
    }

    /**
     * Only a larger keep count, or switching it back on, asks for more room.
     * Renaming a schedule on a server that is already over its limit (an admin
     * lowered it) should still work.
     */
    protected function claimsSlots(): bool
    {
        $schedule = $this->scheduleBeingChanged();
        $enabled = $this->boolean('is_enabled', $schedule->is_enabled);

        if (! $enabled) {
            return false;
        }

        return ! $schedule->is_enabled
            || ($this->has('keep') && (int) $this->input('keep') > $schedule->keep);
    }
}
