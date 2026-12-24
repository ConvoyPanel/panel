<?php

namespace App\Http\Requests\Concerns;

use App\Enums\Server\Backup\BackupFrequency;
use App\Support\Backups\BackupCadence;
use Illuminate\Validation\Rules\Enum;

/**
 * The cadence fields a schedule, a policy and a client's change to a policy
 * all take: frequency, weekdays or day of month, and a UTC time.
 *
 * A cadence is sent whole or not at all. Sending only a time would leave the
 * server to guess which frequency it belonged with.
 */
trait ValidatesBackupCadence
{
    /**
     * @return array<string, mixed>
     */
    protected function cadenceRules(bool $required): array
    {
        $frequency = $required ? ['required'] : ['required_with:time,weekdays,day_of_month'];
        $time = $required ? ['required'] : ['required_with:frequency'];

        return [
            'frequency' => [...$frequency, new Enum(BackupFrequency::class)],
            'weekdays' => ['exclude_unless:frequency,weekly', 'required', 'array', 'min:1', 'max:7'],
            'weekdays.*' => ['integer', 'between:1,7', 'distinct'],
            'day_of_month' => ['exclude_unless:frequency,monthly', 'required', 'integer', 'between:1,28'],
            'time' => [...$time, 'string', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/D'],
        ];
    }

    /** Whether this request carries a cadence. */
    public function hasCadence(): bool
    {
        return $this->filled('frequency');
    }

    public function cadence(): BackupCadence
    {
        return BackupCadence::make(
            $this->validated('frequency'),
            $this->validated('time'),
            $this->validated('weekdays'),
            $this->validated('day_of_month'),
        );
    }
}
