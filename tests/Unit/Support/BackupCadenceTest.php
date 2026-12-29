<?php

use App\Enums\Server\Backup\BackupFrequency;
use App\Support\Backups\BackupCadence;
use Carbon\CarbonImmutable;

it('runs a daily cadence later today, or tomorrow once the time has passed', function (): void {
    $cadence = BackupCadence::make('daily', '03:00');

    expect($cadence->nextAfter(CarbonImmutable::parse('2026-12-07 01:00', 'UTC'))->toDateTimeString())
        ->toBe('2026-12-07 03:00:00')
        ->and($cadence->nextAfter(CarbonImmutable::parse('2026-12-07 03:00', 'UTC'))->toDateTimeString())
        ->toBe('2026-12-08 03:00:00')
        ->and($cadence->nextAfter(CarbonImmutable::parse('2026-12-07 22:00', 'UTC'))->toDateTimeString())
        ->toBe('2026-12-08 03:00:00');
});

it('runs a weekly cadence on the chosen weekdays only', function (): void {
    // 2026-12-07 is a Monday.
    $cadence = BackupCadence::make('weekly', '04:30', [3, 6]);

    expect($cadence->nextAfter(CarbonImmutable::parse('2026-12-07 12:00', 'UTC'))->toDateTimeString())
        ->toBe('2026-12-09 04:30:00')
        ->and($cadence->nextAfter(CarbonImmutable::parse('2026-12-09 04:30', 'UTC'))->toDateTimeString())
        ->toBe('2026-12-12 04:30:00')
        ->and($cadence->nextAfter(CarbonImmutable::parse('2026-12-12 05:00', 'UTC'))->toDateTimeString())
        ->toBe('2026-12-16 04:30:00');
});

it('runs a monthly cadence on its day, into the next month and year', function (): void {
    $cadence = BackupCadence::make('monthly', '00:00', dayOfMonth: 15);

    expect($cadence->nextAfter(CarbonImmutable::parse('2026-12-14 23:59', 'UTC'))->toDateTimeString())
        ->toBe('2026-12-15 00:00:00')
        ->and($cadence->nextAfter(CarbonImmutable::parse('2026-12-15 00:00', 'UTC'))->toDateTimeString())
        ->toBe('2027-01-15 00:00:00');
});

it('counts in UTC whatever zone the moment comes in', function (): void {
    $cadence = BackupCadence::make('daily', '03:00');

    // 22:00 in New York on the 6th is 03:00 UTC on the 7th, which is not strictly after it.
    expect($cadence->nextAfter(CarbonImmutable::parse('2026-12-06 22:00', 'America/New_York'))->toDateTimeString())
        ->toBe('2026-12-08 03:00:00');
});

it('drops the fields its frequency does not use', function (): void {
    $cadence = BackupCadence::make('daily', '03:00', [1, 2], 12);

    expect($cadence->toAttributes())->toBe([
        'frequency' => 'daily',
        'weekdays' => null,
        'day_of_month' => null,
        'time' => '03:00',
    ]);

    expect(BackupCadence::make(BackupFrequency::WEEKLY, '03:00', ['5', 1, 5])->weekdays)->toBe([1, 5]);
});

it('refuses a cadence that could never run', function (string $frequency, string $time, ?array $weekdays, ?int $day): void {
    BackupCadence::make($frequency, $time, $weekdays, $day);
})->with([
    'weekly with no days' => ['weekly', '03:00', [], null],
    'monthly on the 31st' => ['monthly', '03:00', null, 31],
    'a time that is not one' => ['daily', '25:00', null, null],
])->throws(InvalidArgumentException::class);
