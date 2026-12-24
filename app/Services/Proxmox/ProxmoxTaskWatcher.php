<?php

namespace App\Services\Proxmox;

use App\Data\Server\Proxmox\Activity\TaskData;
use App\Enums\Activity\TaskExitStatus;
use App\Enums\Activity\TaskStatus;
use App\Models\Node;
use App\Services\Proxmox\Server\ProxmoxActivityClient;
use App\Services\Servers\Power\ServerPowerLockService;
use Illuminate\Support\Number;
use Illuminate\Support\Sleep;
use Throwable;

/**
 * Sees a Proxmox task through.
 *
 * An asynchronous Proxmox call answers with a task ID as soon as it accepts the
 * request, so it says nothing about whether the work was done. A lock it couldn't
 * take, a config that changed underneath it or a full storage only show up in the
 * task's exit status.
 */
class ProxmoxTaskWatcher
{
    private const POLL_INTERVAL_US = 500_000;

    public function __construct(private ProxmoxActivityClient $activity) {}

    /**
     * Poll the task until it stops, or until `$seconds` have passed.
     *
     * @return ?TaskData the finished task, or null if it was still running
     */
    public function await(Node $node, string $upid, int $seconds = 30): ?TaskData
    {
        $polls = intdiv($seconds * 1_000_000, self::POLL_INTERVAL_US);

        for ($poll = 0; ; $poll++) {
            $task = $this->finished($node, $upid);

            if ($task !== null || $poll >= $polls) {
                return $task;
            }

            Sleep::usleep(self::POLL_INTERVAL_US);
        }
    }

    /**
     * The task if it has stopped, or null while it runs.
     *
     * Also null when its status can't be read: it isn't always readable the
     * instant a task starts, and an old one can be rotated out of the node's log.
     */
    public function finished(Node $node, string $upid): ?TaskData
    {
        try {
            $task = $this->activity->setNode($node)->getStatus($upid);
        } catch (Throwable) {
            return null;
        }

        return $task->status === TaskStatus::RUNNING ? null : $task;
    }

    /**
     * Why the task failed, or null if it didn't.
     *
     * PVE reports `OK` (or `WARNINGS`) on success and its raw error string on
     * failure. A task carrying no exit status at all is taken as a success, the
     * same reading {@see ServerPowerLockService} gives it.
     */
    public function failureReason(TaskData $task): ?string
    {
        return $task->exitStatus instanceof TaskExitStatus ? null : $task->exitStatus;
    }

    /**
     * What a node downloaded when it wasn't the file, or null when the task's log doesn't tell.
     * Proxmox saves whatever comes and then only says that the checksum is wrong.
     */
    public function wrongDownload(Node $node, string $upid, ?int $expectedBytes = null): ?string
    {
        // What wget was answered is at the top, before its progress.
        $log = rescue(fn () => $this->activity->setNode($node)->getLogsByTask($upid)->pluck('text'), collect(), report: false);
        $bytes = $type = null;

        foreach ($log as $line) {
            if (preg_match('/\bERROR (\d{3}): ([^.]+)/', $line, $matches) === 1) {
                return __('Got an error instead of the file: :error.', ['error' => "{$matches[1]} {$matches[2]}"]);
            }

            // After a redirect, the last one counts.
            if (preg_match('/^Length:\s+(\d+|unspecified)(?:.*\[([^\]]+)\])?/', $line, $matches) === 1) {
                $bytes = is_numeric($matches[1]) ? (int) $matches[1] : null;
                $type = $matches[2] ?? null;
            }
        }

        return match (true) {
            $type === 'text/html' && $bytes === null => __('Got a web page instead of the file.'),
            $type === 'text/html' => __('Got a web page of :got bytes instead of the file.', ['got' => Number::format($bytes)]),
            $bytes !== null && $expectedBytes !== null && $bytes !== $expectedBytes => __('Got :got bytes, but the file has :expected.', [
                'got' => Number::format($bytes),
                'expected' => Number::format($expectedBytes),
            ]),
            default => null,
        };
    }
}
