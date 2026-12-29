<?php

namespace App\Models\Concerns;

use App\Enums\Server\Backup\BackupFrequency;
use App\Support\Backups\BackupCadence;
use Carbon\CarbonImmutable;

/**
 * Reads and writes the four cadence columns as one {@see BackupCadence}.
 *
 * @property ?BackupFrequency $frequency
 * @property ?list<int> $weekdays
 * @property ?int $day_of_month
 * @property ?string $time
 * @property ?CarbonImmutable $next_run_at
 */
trait HasBackupCadence
{
    /**
     * Keep `next_run_at` in step with the cadence.
     *
     * Recounted from now whenever the cadence changes or the row is switched
     * back on, so turning a weekly schedule on again on a Friday does not fire
     * at once for the Monday it was off. A row with no cadence (an override that
     * only turns a policy off) has no next run of its own.
     */
    public static function bootHasBackupCadence(): void
    {
        static::saving(function (self $model): void {
            $cadence = $model->cadence();

            if ($cadence === null) {
                $model->next_run_at = null;

                return;
            }

            $switchedOn = $model->isDirty('is_enabled') && $model->is_enabled;

            if ($model->next_run_at === null || $switchedOn || $model->isDirty(['frequency', 'weekdays', 'day_of_month', 'time'])) {
                $model->next_run_at = $cadence->nextAfter(CarbonImmutable::now());
            }
        });
    }

    /**
     * Validation rules for the cadence columns, merged into the model's own.
     *
     * @return array<string, mixed>
     */
    protected static function cadenceRules(bool $nullable = false): array
    {
        $presence = $nullable ? 'nullable' : 'required';

        return [
            'frequency' => [$presence, 'string', 'in:daily,weekly,monthly'],
            'weekdays' => ['nullable', 'array'],
            'weekdays.*' => ['integer', 'between:1,7'],
            'day_of_month' => ['nullable', 'integer', 'between:1,28'],
            'time' => [$presence, 'string', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
        ];
    }

    /** @return array<string, string> */
    protected static function cadenceCasts(): array
    {
        return [
            'frequency' => BackupFrequency::class,
            'weekdays' => 'array',
            'day_of_month' => 'integer',
            'next_run_at' => 'immutable_datetime',
            'last_run_at' => 'immutable_datetime',
        ];
    }

    /** Null only on an override that changed nothing. */
    public function cadence(): ?BackupCadence
    {
        if ($this->frequency === null || $this->time === null) {
            return null;
        }

        return BackupCadence::make($this->frequency, $this->time, $this->weekdays, $this->day_of_month);
    }

    /**
     * Store a cadence. The next run follows on save.
     */
    public function fillCadence(BackupCadence $cadence): static
    {
        return $this->fill($cadence->toAttributes());
    }
}
