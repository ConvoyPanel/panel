<?php

namespace App\Listeners;

use Illuminate\Contracts\Redis\Factory as Redis;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;
use Laravel\Horizon\Events\MasterSupervisorLooped;
use Laravel\Horizon\SupervisorProcess;

/**
 * Gives the jobs of workers that died back to the queue.
 *
 * A machine that is rebooted stops Redis and the workers at the same moment, so a running job
 * stays reserved until the queue's `retry_after`, which is longer than the longest job. When
 * Horizon starts and no other Horizon runs, whatever was reserved before belongs to nobody.
 *
 * Lives as long as the Horizon process, so what it remembers is about this start.
 */
class ReleaseOrphanedJobs
{
    /** Horizon lists one that died for 14 seconds after its last sign of life. */
    private const SECONDS_UNTIL_FORGOTTEN = 20;

    private ?int $startedAt = null;

    private bool $isDone = false;

    public function __construct(private MasterSupervisorRepository $masters, private Redis $redis) {}

    public function handle(MasterSupervisorLooped $event): void
    {
        if ($this->isDone) {
            return;
        }

        $this->startedAt ??= now()->getTimestamp();

        if (array_diff($this->masters->names(), [$event->master->name]) !== []) {
            // Still there after this long, it is alive, and the jobs can be its own.
            $this->isDone = now()->getTimestamp() - $this->startedAt > self::SECONDS_UNTIL_FORGOTTEN;

            return;
        }

        $this->isDone = true;

        $event->master->supervisors
            ->flatMap(fn (SupervisorProcess $supervisor) => array_map(
                fn (string $queue) => [$supervisor->options->connection, trim($queue)],
                explode(',', $supervisor->options->queue),
            ))
            ->unique()
            ->each(fn (array $queue) => $this->release(...$queue));
    }

    private function release(string $connection, string $queue): void
    {
        $config = config("queue.connections.{$connection}");

        if (($config['driver'] ?? null) !== 'redis') {
            return;
        }

        $redis = $this->redis->connection($config['connection'] ?? null);
        $reserved = "queues:{$queue}:reserved";

        // A job's score is when it may be tried again, so this leaves out what this Horizon's
        // own workers took. The next worker to look for a job puts the rest back in line.
        $jobs = $redis->zrangebyscore($reserved, '-inf', '('.($this->startedAt + $config['retry_after']));

        foreach ($jobs as $job) {
            // Not zAdd: that would bring back a job that has gone in the meantime.
            $redis->eval(
                "if redis.call('zscore', KEYS[1], ARGV[1]) then redis.call('zadd', KEYS[1], ARGV[2], ARGV[1]) end",
                1,
                $reserved,
                $job,
                now()->getTimestamp(),
            );
        }
    }
}
