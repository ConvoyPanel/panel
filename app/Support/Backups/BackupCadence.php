<?php

namespace App\Support\Backups;

use App\Enums\Server\Backup\BackupFrequency;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use InvalidArgumentException;

/**
 * When a backup schedule or policy runs: daily, on chosen weekdays, or on one
 * day of the month, at a time of day in UTC.
 *
 * UTC because the panel, its nodes and its clients can each sit in a different
 * zone, and a schedule that moves an hour twice a year is a schedule nobody can
 * reason about. The interface says "UTC" next to every time it shows.
 *
 * Monthly days stop at 28 so every month has the day, which saves inventing a
 * rule for "the 31st" in April.
 */
final readonly class BackupCadence
{
    /**
     * @param  list<int>  $weekdays  ISO weekdays, 1 (Monday) to 7, for a weekly cadence
     */
    public function __construct(
        public BackupFrequency $frequency,
        public string $time,
        public array $weekdays = [],
        public ?int $dayOfMonth = null,
    ) {
        if (! preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time)) {
            throw new InvalidArgumentException("Invalid backup time [{$time}].");
        }

        if ($frequency === BackupFrequency::WEEKLY && $weekdays === []) {
            throw new InvalidArgumentException('A weekly cadence needs at least one weekday.');
        }

        if ($frequency === BackupFrequency::MONTHLY && ($dayOfMonth === null || $dayOfMonth < 1 || $dayOfMonth > 28)) {
            throw new InvalidArgumentException('A monthly cadence needs a day from 1 to 28.');
        }
    }

    /**
     * Build from validated input, dropping the fields the frequency does not use
     * so a weekly cadence switched to daily does not keep stale weekdays around.
     *
     * @param  array<int|string>|null  $weekdays
     */
    public static function make(
        BackupFrequency|string $frequency,
        string $time,
        ?array $weekdays = null,
        int|string|null $dayOfMonth = null,
    ): self {
        $frequency = $frequency instanceof BackupFrequency ? $frequency : BackupFrequency::from($frequency);

        $days = array_values(array_unique(array_map('intval', $weekdays ?? [])));
        sort($days);

        return new self(
            frequency: $frequency,
            time: $time,
            weekdays: $frequency === BackupFrequency::WEEKLY ? $days : [],
            dayOfMonth: $frequency === BackupFrequency::MONTHLY && $dayOfMonth !== null ? (int) $dayOfMonth : null,
        );
    }

    /**
     * The first run strictly after the given moment.
     *
     * Strictly, so the runner can pass the minute it just ran in and get the next
     * one. Walks forward a day at a time; a monthly cadence needs at most 31
     * steps, so the bound is generous rather than tight.
     */
    public function nextAfter(DateTimeInterface $after): CarbonImmutable
    {
        $after = CarbonImmutable::instance($after)->utc();
        [$hour, $minute] = array_map('intval', explode(':', $this->time));

        $day = $after->startOfDay();
        for ($i = 0; $i < 400; $i++) {
            $candidate = $day->addDays($i)->setTime($hour, $minute);

            if ($candidate->greaterThan($after) && $this->runsOn($candidate)) {
                return $candidate;
            }
        }

        throw new \LogicException('A backup cadence produced no run within a year.');
    }

    public function runsOn(CarbonImmutable $day): bool
    {
        return match ($this->frequency) {
            BackupFrequency::DAILY => true,
            BackupFrequency::WEEKLY => in_array($day->dayOfWeekIso, $this->weekdays, true),
            BackupFrequency::MONTHLY => $day->day === $this->dayOfMonth,
        };
    }

    /**
     * The model attributes this cadence is stored as.
     *
     * @return array{frequency: string, weekdays: list<int>|null, day_of_month: int|null, time: string}
     */
    public function toAttributes(): array
    {
        return [
            'frequency' => $this->frequency->value,
            'weekdays' => $this->frequency === BackupFrequency::WEEKLY ? $this->weekdays : null,
            'day_of_month' => $this->dayOfMonth,
            'time' => $this->time,
        ];
    }

    public function equals(self $other): bool
    {
        return $this->toAttributes() === $other->toAttributes();
    }
}
