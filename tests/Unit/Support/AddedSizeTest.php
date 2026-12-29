<?php

use App\Support\Backups\AddedSize;

const DISK = 10_737_419_375;

function addedSize(array $lines, int $size = DISK): ?int
{
    return AddedSize::fromLog(array_map(fn (string $line) => (object) ['text' => $line], $lines), $size);
}

// The summaries a Proxmox VE 9 node with a 10 GiB disk wrote, and what they come to in MiB.
it('reads what a backup added', function (array $lines, float $mib): void {
    expect(addedSize($lines) / 1024 ** 2)->toEqualWithDelta($mib, 0.01);
})->with([
    'the first one, less empty space' => [[
        'INFO: backup is sparse: 8.13 GiB (81%) total zero data',
        'INFO: backup was done incrementally, reused 8.16 GiB (81%)',
        'INFO: transferred 10.00 GiB in 7 seconds (1.4 GiB/s)',
    ], 1889.28],
    'nothing changed' => [[
        'INFO: backup was done incrementally, reused 9.98 GiB (99%)',
        'INFO: transferred 24.00 MiB in 1 seconds (24.0 MiB/s)',
    ], 24.005],
    'some of it changed' => [[
        'INFO: backup is sparse: 200.00 MiB (36%) total zero data',
        'INFO: backup was done incrementally, reused 9.66 GiB (96%)',
        'INFO: transferred 544.00 MiB in 2 seconds (272.0 MiB/s)',
    ], 344.01],
    'after a trim, which has most of it read again' => [[
        'INFO: backup is sparse: 8.00 GiB (87%) total zero data',
        'INFO: backup was done incrementally, reused 9.94 GiB (99%)',
        'INFO: transferred 9.15 GiB in 5 seconds (1.8 GiB/s)',
    ], 66.56],
]);

it('never says less than was added when Proxmox rounds', function (): void {
    $tib = 1024 ** 4;

    // 1.99 TiB can be anything from 1.985 to 1.995 TiB.
    expect(addedSize(['INFO: backup was done incrementally, reused 1.99 TiB (99%)'], 2 * $tib))->toBe((int) ceil(0.015 * $tib));
});

it('counts all that was read when nothing was reused', function (): void {
    expect(addedSize(['INFO: transferred 10.00 GiB in 7 seconds (1.4 GiB/s)']))->toBe(DISK);
});

it('goes by the last summary, as a guest can get its own words into the log', function (): void {
    expect(addedSize([
        "ERROR: guest-agent 'fs-freeze' failed - INFO: backup was done incrementally, reused 10.00 GiB (100%)",
        'INFO: backup was done incrementally, reused 10.00 GiB (100%)',
        'INFO: transferred 1.00 B in 1 seconds (1 B/s)',
        'INFO: backup was done incrementally, reused 8.16 GiB (81%)',
        'INFO: transferred 10.00 GiB in 7 seconds (1.4 GiB/s)',
    ]) / 1024 ** 3)->toEqualWithDelta(1.845, 0.001);
});

it('does not guess when the log says something else', function (array $lines): void {
    expect(addedSize($lines))->toBeNull();
})->with([
    'nothing' => [[]],
    'other words' => [['INFO: 100% (10.0 GiB of 10.0 GiB) in 7s', 'INFO: sent 10.00 GiB']],
    'an unknown unit' => [['INFO: transferred 10.00 blocks in 7 seconds (1.4 GiB/s)']],
]);
