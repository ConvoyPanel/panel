<?php

use App\Models\Server;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use Illuminate\Support\Carbon;

afterEach(fn () => Carbon::setTestNow());

it('resets only servers whose anchor falls on today', function (): void {
    Carbon::setTestNow('2026-06-15 00:05:00');

    [, , $due] = createServerModel();
    $due->forceFill(['bandwidth_reset_day' => 15, 'bandwidth_usage' => 500 * 1048576, 'created_at' => '2026-05-20'])->save();

    [, , $notDue] = createServerModel();
    $notDue->forceFill(['bandwidth_reset_day' => 16, 'bandwidth_usage' => 500 * 1048576, 'created_at' => '2026-05-20'])->save();

    $this->artisan('servers:reset-usages')->assertSuccessful();

    expect($due->fresh()->bandwidth_usage)->toBe(0)
        ->and($notDue->fresh()->bandwidth_usage)->toBe(500 * 1048576);
});

it('falls back to the creation day when no anchor is stored', function (): void {
    Carbon::setTestNow('2026-06-15 00:05:00');

    [, , $server] = createServerModel();
    // No explicit anchor; created_at day is 15 -> due today.
    $server->forceFill([
        'bandwidth_reset_day' => null,
        'created_at' => Carbon::parse('2026-05-15 09:00:00'),
    ])->saveQuietly();
    $server->update(['bandwidth_usage' => 500 * 1048576]);

    $this->artisan('servers:reset-usages')->assertSuccessful();

    expect($server->fresh()->bandwidth_usage)->toBe(0);
});

it('collapses anchors past the month length onto the last day', function (): void {
    // 2026 is not a leap year: February has 28 days.
    Carbon::setTestNow('2026-02-28 00:05:00');

    [, , $day31] = createServerModel();
    $day31->forceFill(['bandwidth_reset_day' => 31, 'bandwidth_usage' => 500 * 1048576, 'bandwidth_period_started_at' => '2026-01-31 00:05:00'])->save();

    [, , $day10] = createServerModel();
    $day10->forceFill(['bandwidth_reset_day' => 10, 'bandwidth_usage' => 500 * 1048576, 'bandwidth_period_started_at' => '2026-02-10 00:05:00'])->save();

    $this->artisan('servers:reset-usages')->assertSuccessful();

    expect($day31->fresh()->bandwidth_usage)->toBe(0)
        ->and($day10->fresh()->bandwidth_usage)->toBe(500 * 1048576);
});

it('keeps what the finished period used and sends it', function (): void {
    Webhook::create(['url' => 'https://hooks.example.test', 'events' => ['bandwidth.*'], 'secret' => Webhook::generateSecret()]);
    [, , $server] = createServerModel();
    $server->forceFill([
        'bandwidth_reset_day' => 15,
        'bandwidth_period_started_at' => '2026-05-15 00:05:00',
        'bandwidth_usage' => 700,
        'bandwidth_limit' => 1000,
        'external_id' => 'service-7',
    ])->save();

    Carbon::setTestNow('2026-06-15 00:05:00');
    $this->artisan('servers:reset-usages')->assertSuccessful();
    // Nothing is due twice.
    $this->artisan('servers:reset-usages')->assertSuccessful();

    $period = $server->bandwidthPeriods()->sole();
    expect($period)->usage->toBe(700)->limit->toBe(1000)
        ->and($period->started_at->toDateTimeString())->toBe('2026-05-15 00:05:00')
        ->and($period->ended_at->toDateTimeString())->toBe('2026-06-15 00:05:00')
        ->and($server->fresh()->bandwidthPeriodStart()->toDateTimeString())->toBe('2026-06-15 00:05:00')
        ->and($server->fresh()->bandwidthPeriodEnd()->toDateTimeString())->toBe('2026-07-15 00:00:00');

    $delivery = WebhookDelivery::query()->sole();
    expect($delivery->event)->toBe('bandwidth.reset')
        ->and($delivery->payload['data'])
        ->server->external_id->toBe('service-7')
        ->bandwidth->toBe(['usage' => 700, 'limit' => 1000, 'from' => '2026-05-15T00:05:00+00:00', 'to' => '2026-06-15T00:05:00+00:00']);
});

it('makes up for a day the panel was down', function (): void {
    [, , $server] = createServerModel();
    $server->forceFill(['bandwidth_reset_day' => 15, 'bandwidth_period_started_at' => '2026-05-15 00:05:00', 'bandwidth_usage' => 700])->save();

    Carbon::setTestNow('2026-06-18 00:05:00');
    $this->artisan('servers:reset-usages')->assertSuccessful();

    expect($server->fresh()->bandwidth_usage)->toBe(0)
        ->and($server->fresh()->bandwidthPeriodEnd()->toDateString())->toBe('2026-07-15');
});

it('knows when a period ends', function (string $start, int $day, string $end): void {
    $server = new Server(['bandwidth_reset_day' => $day]);
    $server->bandwidth_period_started_at = $start;

    expect($server->bandwidthPeriodEnd()->toDateTimeString())->toBe("{$end} 00:00:00");
})->with([
    'a month later' => ['2026-05-15 00:05:00', 15, '2026-06-15'],
    'the reset day changed to a later one' => ['2026-05-15 00:05:00', 20, '2026-05-20'],
    'the reset day changed to an earlier one' => ['2026-05-15 00:05:00', 10, '2026-06-10'],
    'the 31st in February' => ['2026-01-31 00:05:00', 31, '2026-02-28'],
    'after the 28th of February' => ['2026-02-28 00:05:00', 31, '2026-03-31'],
    'over the new year' => ['2026-12-14 00:05:00', 14, '2027-01-14'],
]);

it('finds the last reset of the servers there are', function (string $now, string $createdAt, ?int $day, string $start): void {
    [, , $server] = createServerModel();
    $server->forceFill(['created_at' => $createdAt, 'bandwidth_reset_day' => $day])->saveQuietly();

    $migration = require database_path('migrations/2026_12_24_600003_keep_the_bandwidth_of_finished_periods.php');
    $migration->down();
    Carbon::setTestNow($now);
    $migration->up();

    expect($server->fresh()->bandwidth_period_started_at->toDateTimeString())->toBe($start);
})->with([
    'this month' => ['2026-06-20 12:00:00', '2025-01-15 09:00:00', 15, '2026-06-15 00:00:00'],
    'the month before' => ['2026-06-10 12:00:00', '2025-01-15 09:00:00', 15, '2026-05-15 00:00:00'],
    'without a reset day' => ['2026-06-20 12:00:00', '2025-01-15 09:00:00', null, '2026-06-15 00:00:00'],
    'a day the month does not have' => ['2026-03-01 12:00:00', '2025-01-31 09:00:00', 31, '2026-02-28 00:00:00'],
    'a new server' => ['2026-06-20 12:00:00', '2026-06-18 09:00:00', 1, '2026-06-18 09:00:00'],
    'due but not reset yet' => ['2026-06-15 00:03:00', '2025-01-15 09:00:00', 15, '2026-05-15 00:00:00'],
]);
