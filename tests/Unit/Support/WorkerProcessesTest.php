<?php

use App\Support\Jobs\JobQueue;
use App\Support\Jobs\WorkerProcesses;

it('keeps the workers to a third of the memory', function (int $gigabytes, int $processes): void {
    expect(WorkerProcesses::forMemory($gigabytes * 1024 ** 3))->toBe($processes);
})->with([
    [1, WorkerProcesses::FEWEST],
    [4, 22],
    [8, 45],
    [64, WorkerProcesses::MOST],
]);

it('reads how much memory the machine has', function (): void {
    expect(WorkerProcesses::fromMeminfo("MemTotal:        4013176 kB\nMemFree:          201340 kB\n"))->toBe(4013176 * 1024)
        ->and(WorkerProcesses::fromMeminfo(''))->toBe(0)
        ->and(WorkerProcesses::limit())->toBeGreaterThanOrEqual(WorkerProcesses::FEWEST);
});

it('has workers for every queue in each environment', function (): void {
    $supervisors = config('horizon.defaults');

    expect(collect($supervisors)->flatMap(fn (array $supervisor) => $supervisor['queue'])->all())
        ->toContain('default', JobQueue::SYNC);

    foreach (config('horizon.environments') as $environment) {
        expect(array_keys($environment))->toBe(array_keys($supervisors));

        foreach ($environment as $supervisor) {
            expect($supervisor['maxProcesses'])->toBeGreaterThan(0);
        }
    }
});
