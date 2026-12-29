<?php

use App\Support\Database\ColumnValue;

it('reads a bigint only from digits that fit one', function (mixed $value, ?int $expected): void {
    expect(ColumnValue::bigint($value))->toBe($expected);
})->with([
    'an ID' => ['42', 42],
    'a negative' => ['-7', -7],
    'the largest' => ['9223372036854775807', PHP_INT_MAX],
    'past the range' => ['9223372036854775808', null],
    'a word' => ['abc', null],
    'a decimal' => ['1.5', null],
    // QueryBuilder turns `true` into a boolean, which filter_var() reads as 1.
    'a boolean' => [true, null],
    'a list' => [['1'], null],
]);

it('reads an integer only within the column\'s 32 bits', function (): void {
    expect(ColumnValue::integer('2147483647'))->toBe(2147483647)
        ->and(ColumnValue::integer('2147483648'))->toBeNull()
        ->and(ColumnValue::integer('-2147483649'))->toBeNull();
});

it('reads a boolean the ways Postgres writes one', function (mixed $value, ?bool $expected): void {
    expect(ColumnValue::boolean($value))->toBe($expected);
})->with([
    [true, true],
    ['yes', true],
    ['1', true],
    ['off', false],
    ['maybe', null],
    ['2', null],
]);

it('reads a UUID in any case, and nothing else', function (): void {
    expect(ColumnValue::uuid('0E4F1E56-93E5-4B39-9C69-6E4C7A1B2D3F'))->toBe('0e4f1e56-93e5-4b39-9c69-6e4c7a1b2d3f')
        ->and(ColumnValue::uuid('0e4f1e56'))->toBeNull();
});

it('reads an IP of either family, and nothing else', function (): void {
    expect(ColumnValue::inet('192.0.2.1'))->toBe('192.0.2.1')
        ->and(ColumnValue::inet('2001:db8::1'))->toBe('2001:db8::1')
        ->and(ColumnValue::inet('192.0.2.0/24'))->toBeNull()
        ->and(ColumnValue::inet('web'))->toBeNull();
});

it('reads a MAC the way the column is compared', function (): void {
    expect(ColumnValue::macaddr('bc-24-11-87-bf-59'))->toBe('BC:24:11:87:BF:59')
        ->and(ColumnValue::macaddr('bc:24'))->toBeNull();
});

it('reads an ISO 8601 time into the app\'s timezone', function (string $value, string $expected): void {
    expect(ColumnValue::timestamp($value)?->format('Y-m-d H:i:s e'))->toBe($expected);
})->with([
    'a date' => ['2026-12-01', '2026-12-01 00:00:00 UTC'],
    'a time' => ['2026-12-01T10:30', '2026-12-01 10:30:00 UTC'],
    'with an offset' => ['2026-12-01T12:00:00+02:00', '2026-12-01 10:00:00 UTC'],
    'in UTC' => ['2026-12-01T12:00:00.250Z', '2026-12-01 12:00:00 UTC'],
]);

it('reads no time from anything else', function (string $value): void {
    expect(ColumnValue::timestamp($value))->toBeNull();
})->with([
    'a word' => 'garbage',
    // Which Carbon reads as a Unix time.
    'a number' => '1.5',
    // Which Carbon reads as now, in military timezone A.
    'a letter' => 'a',
    // Which PHP rolls over into March.
    'a day the month lacks' => '2026-02-31',
    'year zero' => '0000-01-01',
]);
