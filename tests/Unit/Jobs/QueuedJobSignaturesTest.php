<?php

use App\Jobs\Server\CloneVmJob;
use App\Support\Jobs\QueuedJobSignatures;

it('has a snapshot that matches the queued jobs in the tree', function (): void {
    // Convoy's long Proxmox operations re-enqueue themselves until the remote task finishes, so
    // an upgrade always executes payloads that the previous release serialized — there is no
    // moment when the queue is reliably empty to drain it at. A constructor that changed without
    // anyone noticing is how those payloads get stranded.
    //
    // If this failed because you meant to change a job, run:
    //
    //   php artisan maintenance:refresh-job-signatures
    //
    // then read the diff. A parameter that was removed, renamed, reordered or retyped needs the
    // old class kept around for a release; a newly *promoted* parameter needs a default in the
    // class body, because unserialize() skips the constructor and leaves it uninitialized.
    // See App\Support\Jobs\QueuedJobSignatures.
    expect(QueuedJobSignatures::current())->toBe(QueuedJobSignatures::recorded());
});

it('can run the jobs that the last release queued', function (): void {
    // The snapshot of that release. Without a default in the class body, a property that a job
    // got since is uninitialized after unserialize(), and the first read of it throws. Replace
    // the file with the snapshot of each new release.
    $released = require base_path('tests/Fixtures/Jobs/signatures-v6.0.0-alpha.8.php');
    $current = QueuedJobSignatures::current();
    $problems = [];

    foreach ($released as $class => $parameters) {
        if (! isset($current[$class])) {
            $problems[] = "{$class} is gone";

            continue;
        }

        $reflection = new ReflectionClass($class);
        $job = $reflection->newInstanceWithoutConstructor();

        foreach (array_diff(
            array_column($current[$class], 'name'),
            array_column($parameters, 'name'),
        ) as $added) {
            if ($reflection->hasProperty($added) && ! $reflection->getProperty($added)->isInitialized($job)) {
                $problems[] = "{$class}::\${$added} has no default in the class body";
            }
        }
    }

    expect($problems)->toBe([]);
});

it('records every queued job', function (): void {
    // Guards the discovery itself: a filter that silently stopped matching would make the
    // snapshot pass by covering nothing.
    expect(QueuedJobSignatures::recorded())->not->toBeEmpty()
        ->and(array_keys(QueuedJobSignatures::recorded()))
        ->toContain(CloneVmJob::class);
});
