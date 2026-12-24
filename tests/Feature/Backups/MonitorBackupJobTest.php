<?php

use App\Jobs\Server\MonitorBackupJob;
use App\Models\Backup;
use Illuminate\Bus\UniqueLock;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/** @param  list<string>  $lines */
function fakeBackupTask(string $status, array $lines, string $exitStatus = 'OK'): void
{
    fakeProxmox([
        '*/tasks/*/status' => Http::response(taskStatusFixture([
            'type' => 'vzdump',
            'status' => $status,
            'exitstatus' => $status === 'running' ? null : $exitStatus,
        ]), 200),
        // Pages the way PVE does, so a short `limit` loses the tail.
        '*/tasks/*/log*' => function (Request $request) use ($lines) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return Http::response(['data' => collect($lines)
                ->map(fn (string $line, int $i) => ['n' => $i + 1, 't' => $line])
                ->slice((int) ($query['start'] ?? 0), (int) ($query['limit'] ?? 50))
                ->values()
                ->all(),
            ], 200);
        },
        '*/content?*' => Http::response(['data' => []], 200),
    ]);
}

beforeEach(function () {
    [, , $server] = createServerModel();
    $this->backup = Backup::factory()->for($server)->create([
        'storage_id' => $server->storage_id,
        'file_name' => null,
        'size' => 0,
        'completed_at' => null,
    ]);
});

function monitor(Backup $backup): void
{
    app()->call([new MonitorBackupJob($backup, 'dummy-upid'), 'handle']);
}

it('records the last percent vzdump reported while the backup runs', function () {
    fakeBackupTask('running', [
        "INFO: creating vzdump archive '/mnt/dump/vzdump-qemu-100-2026_12_17-03_00_00.vma.zst'",
        'INFO: started backup task',
        'INFO:   0% (0.0 B of 32.0 GiB) in 0s, read: 0 B/s, write: 0 B/s',
        'INFO:   7% (2.3 GiB of 32.0 GiB) in 3s, read: 780.1 MiB/s, write: 210.4 MiB/s',
        'INFO:  42% (13.4 GiB of 32.0 GiB) in 18s, read: 750.0 MiB/s, write: 205.0 MiB/s',
    ]);

    monitor($this->backup);

    expect($this->backup->fresh())
        ->progress->toBe(42)
        ->completed_at->toBeNull();
});

it('leaves progress empty until vzdump writes a progress line', function () {
    fakeBackupTask('running', ['INFO: starting new backup job: vzdump 100']);

    monitor($this->backup);

    expect($this->backup->fresh()->progress)->toBeNull();
});

it('finds the error line past the first hundred lines of a long log', function () {
    $lines = ["INFO: creating vzdump archive '/mnt/dump/vzdump-qemu-100-2026_12_17-03_00_00.vma.zst'"];
    foreach (range(0, 150) as $i) {
        $lines[] = sprintf('INFO: %3d%% (1.0 GiB of 32.0 GiB) in %ds', min($i, 99), $i);
    }
    $lines[] = 'ERROR: job failed with err -28 - No space left on device';
    fakeBackupTask('stopped', $lines, 'job errors');

    monitor($this->backup);

    expect($this->backup->fresh())
        ->error_message->toBe('job failed with err -28 - No space left on device')
        ->completed_at->not->toBeNull();
});

it('follows a backup again once its job is gone, and only then', function () {
    Queue::fake();
    $this->backup->forceFill(['task_upid' => 'dummy-upid', 'created_at' => now()->subMinutes(10)])->save();

    // It still has its job, which holds the lock.
    MonitorBackupJob::dispatch($this->backup, 'dummy-upid');
    $this->artisan('maintenance:resume-lost-backups');
    Queue::assertPushedTimes(MonitorBackupJob::class, 1);

    // Redis lost its data, and the lock with it.
    $loseLock = fn () => (new UniqueLock(Cache::store()))->release(new MonitorBackupJob($this->backup, 'dummy-upid'));
    $loseLock();
    $this->artisan('maintenance:resume-lost-backups');
    Queue::assertPushedTimes(MonitorBackupJob::class, 2);

    $this->backup->update(['completed_at' => now()]);
    $loseLock();
    $this->artisan('maintenance:resume-lost-backups');
    Queue::assertPushedTimes(MonitorBackupJob::class, 2);
});
