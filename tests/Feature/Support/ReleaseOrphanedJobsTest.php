<?php

use App\Listeners\ReleaseOrphanedJobs;
use Illuminate\Contracts\Redis\Factory;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;
use Laravel\Horizon\Events\MasterSupervisorLooped;
use Laravel\Horizon\MasterSupervisor;
use Laravel\Horizon\SupervisorOptions;
use Laravel\Horizon\SupervisorProcess;

beforeEach(function (): void {
    $this->freezeSecond();
    config(['queue.connections.redis' => ['driver' => 'redis', 'connection' => 'default', 'retry_after' => 330]]);

    // The reserved jobs, each with the time it may be tried again.
    $this->redis = new class
    {
        /** @var array<string, int> */
        public array $reserved = [];

        public function zrangebyscore(string $key, string $min, string $max): array
        {
            expect($key)->toBe('queues:default:reserved')->and($max)->toStartWith('(');

            return array_keys(array_filter($this->reserved, fn (int $score) => $score < (int) substr($max, 1)));
        }

        public function zadd(string $key, string $option, int $score, string $job): void
        {
            expect($option)->toBe('XX');
            $this->reserved[$job] = $score;
        }
    };
    $factory = Mockery::mock(Factory::class);
    $factory->shouldReceive('connection')->with('default')->andReturn($this->redis);

    $this->alive = ['new-abcd'];
    $masters = Mockery::mock(MasterSupervisorRepository::class);
    $masters->shouldReceive('names')->andReturnUsing(fn () => $this->alive);

    $master = Mockery::mock(MasterSupervisor::class);
    $master->name = 'new-abcd';
    $options = new SupervisorOptions('supervisor-1', 'redis', 'default');
    $supervisor = Mockery::mock(SupervisorProcess::class);
    $supervisor->options = $options;
    $master->supervisors = collect([$supervisor]);

    $listener = new ReleaseOrphanedJobs($masters, $factory);
    $this->loop = fn () => $listener->handle(new MasterSupervisorLooped($master));
});

it('gives back what was reserved before Horizon started, once the old one is gone', function (): void {
    $this->redis->reserved = ['left behind' => now()->getTimestamp() + 320];
    $this->alive = ['new-abcd', 'old-wxyz'];

    // Redis kept the old one's last sign of life through the reboot.
    ($this->loop)();
    expect($this->redis->reserved['left behind'])->toBeGreaterThan(now()->getTimestamp());

    $this->travel(15)->seconds();
    $this->alive = ['new-abcd'];
    $this->redis->reserved['our own'] = now()->getTimestamp() + 330;
    $own = $this->redis->reserved['our own'];
    ($this->loop)();

    expect($this->redis->reserved)->toBe(['left behind' => now()->getTimestamp(), 'our own' => $own]);
});

it('leaves the jobs of another running Horizon alone', function (): void {
    $this->redis->reserved = ['running elsewhere' => $score = now()->getTimestamp() + 320];
    $this->alive = ['new-abcd', 'other-wxyz'];

    ($this->loop)();
    $this->travel(21)->seconds();
    ($this->loop)();
    // It stops later, for an update. What it was doing is its own to hand back.
    $this->alive = ['new-abcd'];
    ($this->loop)();

    expect($this->redis->reserved['running elsewhere'])->toBe($score);
});
