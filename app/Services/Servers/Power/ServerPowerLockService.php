<?php

namespace App\Services\Servers\Power;

use App\Data\Server\Power\PendingPowerActionData;
use App\Data\Server\Power\PowerActionResultData;
use App\Data\Server\Proxmox\Activity\TaskData;
use App\Data\Server\Proxmox\ServerStateData;
use App\Enums\Activity\TaskExitStatus;
use App\Enums\Activity\TaskStatus;
use App\Enums\Server\FailureCause;
use App\Enums\Server\PowerCommand;
use App\Enums\Server\PowerState;
use App\Exceptions\Http\Server\PowerActionInProgressException;
use App\Exceptions\Proxmox\RequestException;
use App\Jobs\Server\FinishPowerActionJob;
use App\Models\AuditLog;
use App\Models\Server;
use App\Services\Proxmox\Server\ProxmoxActivityClient;
use App\Services\Proxmox\Server\ProxmoxPowerClient;
use App\Services\Proxmox\Server\ProxmoxServerClient;
use App\Support\StoredData;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;

/**
 * Guards interactive power commands with a short-lived per-server lock so a user
 * cannot spam start/stop/reboot and enqueue conflicting Proxmox tasks.
 *
 * The lock doubles as the "pending action" record: a single atomic cache entry
 * (`Cache::add` is SETNX-with-TTL) holds which command is in flight and when it
 * was requested. Laravel's cache lock only tracks owner/expiry — no payload — so
 * the record lives in the value instead of a separate mutex.
 *
 * Handing the command to Proxmox does not end the action, so the lock is not
 * released there — Proxmox hands back a task UPID and keeps working. The record
 * carries that UPID; resolve(), which the state endpoints and the next command
 * call, asks Proxmox whether the task has finished and releases the lock the
 * moment it has. The TTL
 * is only a backstop: for a command that returned no UPID, or a task Proxmox can
 * no longer report on, the lock still self-clears after the window.
 *
 * A shutdown and a restart wait for the guest, for up to five minutes. A command
 * that cuts the power doesn't have to: see takeOver().
 *
 * A restart is kept in a record of its own as well, which outlives the lock. The
 * guest can stop after Proxmox gave up on it, and is started again then: see
 * {@see FinishPowerActionJob}.
 */
class ServerPowerLockService
{
    /**
     * How long a single power action holds the lock. Sized to cover a typical
     * Proxmox power transition; a stuck action self-clears after this window.
     */
    public const TTL_SECONDS = 60;

    /** The commands that ask the guest to shut down and wait for it. */
    private const WAITING_COMMANDS = [PowerCommand::SHUTDOWN, PowerCommand::RESTART];

    /** How long a guest that didn't shut down in time is still started again once it stops. */
    public const RESTART_KEPT_SECONDS = 3600;

    /**
     * How long a finished action's outcome lingers so the UI can turn its
     * in-progress toast into a success/failure message. Long enough to survive
     * the poll that observes the release (and a quick page reload right after),
     * short enough that a stale result never resurfaces on a later visit.
     */
    public const RESULT_TTL_SECONDS = 30;

    /** A shutdown that ended at most this many seconds early used up its time: clocks are rounded. */
    private const SHUTDOWN_MARGIN_SECONDS = 5;

    /** How long a guest that shut down for a restart has to come back. */
    private const START_AGAIN_SECONDS = 30;

    public function __construct(private ProxmoxActivityClient $activity, private ProxmoxServerClient $servers) {}

    public function key(Server $server): string
    {
        return "server:{$server->id}:power-action";
    }

    public function resultKey(Server $server): string
    {
        return "server:{$server->id}:power-action:result";
    }

    public function restartKey(Server $server): string
    {
        return "server:{$server->id}:unfinished-restart";
    }

    /**
     * Atomically claim the lock for $command. Throws if another power action is
     * still in flight for this server.
     *
     * The task UPID isn't known yet — Proxmox only returns it once the command
     * is sent — so it is attached afterwards by attachTask(). The claim has to
     * happen first, before touching Proxmox, or two requests could both send.
     *
     * @throws PowerActionInProgressException
     * @throws RequestException
     * @throws ConnectionException
     */
    public function acquire(Server $server, PowerCommand $command): PendingPowerActionData
    {
        $pending = new PendingPowerActionData($command, now()->toIso8601String());

        // The one before may have ended without anybody looking, as for a script that sends one
        // command after another and never reads the state.
        if (! $this->claim($server, $pending) && ($this->isInFlight($server) || ! $this->claim($server, $pending))) {
            throw new PowerActionInProgressException;
        }

        $this->supersede($server, $pending);

        return $pending;
    }

    /** @phpstan-impure */
    private function claim(Server $server, PendingPowerActionData $pending): bool
    {
        return Cache::add($this->key($server), [
            'action' => StoredData::toArray($pending),
            'upid' => null,
        ], $this->ttl($pending->command));
    }

    /**
     * Whether the action that holds the lock is still going on. Releases the lock if it isn't.
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    private function isInFlight(Server $server): bool
    {
        $isRestart = $this->pending($server)?->command === PowerCommand::RESTART || $this->isStartedAfter($server);

        return $this->resolve($server, $isRestart ? $this->servers->setServer($server)->getState() : null) !== null;
    }

    /**
     * Claim the lock for a command that cuts the power, from the shutdown or restart that holds it
     * while the guest shuts down. The task of that one has to be stopped, because Proxmox lets
     * nothing else at the guest before it ends.
     *
     * @return array{PendingPowerActionData, array<string, mixed>}|null the claim and the record it
     *                                                                  replaced, or null when no
     *                                                                  shutdown is being waited for
     */
    public function takeOver(Server $server, PowerCommand $command): ?array
    {
        $record = Cache::get($this->key($server));

        if (! $record || ! $this->isWaiting($server)) {
            return null;
        }

        $pending = new PendingPowerActionData($command, now()->toIso8601String());

        Cache::put($this->key($server), ['action' => StoredData::toArray($pending), 'upid' => null], $this->ttl($command));

        $this->supersede($server, $pending);

        return [$pending, $record];
    }

    /**
     * Give the lock back to the command it was taken over from.
     *
     * @param  array<string, mixed>  $record
     */
    public function restore(Server $server, array $record): void
    {
        $pending = $this->action($record);

        Cache::put($this->key($server), $record, $this->ttl($pending->command));
        $this->supersede($server, $pending);
        $this->updateRestart($server, ['entry' => $record['entry'] ?? null]);
    }

    /**
     * Stop waiting for a guest that is shutting down, for whatever has to stop it now: a
     * suspension, a deletion or a rebuild.
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    public function endWait(Server $server): void
    {
        $this->forgetRestart($server);

        $record = Cache::get($this->key($server));

        if (! $record || ! $this->isWaiting($server)) {
            return;
        }

        $this->endTask($server, $record);
        $this->release($server);
    }

    /**
     * Stop the task a record watches. One that has ended is left as it is.
     *
     * @param  array<string, mixed>  $record
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    public function endTask(Server $server, array $record): void
    {
        if (is_string($record['upid'] ?? null)) {
            $this->activity->setNode($server->node)->stop($record['upid']);
        }
    }

    /** What a command that was just claimed makes of the ones before it. */
    private function supersede(Server $server, PendingPowerActionData $pending): void
    {
        // Drop the previous outcome so a stale success/failure can't sit alongside
        // the action now in flight.
        Cache::forget($this->resultKey($server));

        $pending->command === PowerCommand::RESTART
            ? $this->keepRestart($server, $pending)
            : $this->forgetRestart($server);
    }

    /** Remember that the guest has to run again once it has stopped. */
    public function keepRestart(Server $server, PendingPowerActionData $pending): void
    {
        Cache::put(
            $this->restartKey($server),
            ['requested_at' => $pending->requestedAt],
            ProxmoxPowerClient::SHUTDOWN_TIMEOUT + self::RESTART_KEPT_SECONDS,
        );
    }

    public function forgetRestart(Server $server): void
    {
        Cache::forget($this->restartKey($server));
    }

    /**
     * The restart that the guest hasn't come back from yet.
     *
     * @return array{requested_at: string, entry?: ?int, is_starting?: bool}|null
     */
    public function unfinishedRestart(Server $server): ?array
    {
        return Cache::get($this->restartKey($server));
    }

    /** The start that finishes the restart has been sent. */
    public function markStarting(Server $server): void
    {
        $this->updateRestart($server, ['is_starting' => true]);
    }

    /** @param array<string, mixed> $values */
    private function updateRestart(Server $server, array $values): void
    {
        if ($restart = $this->unfinishedRestart($server)) {
            Cache::put(
                $this->restartKey($server),
                [...$restart, ...$values],
                ProxmoxPowerClient::SHUTDOWN_TIMEOUT + self::RESTART_KEPT_SECONDS,
            );
        }
    }

    /** The guest did come back, so the entry of its restart doesn't read as failed anymore. */
    public function markSucceeded(?int $entryId): void
    {
        if ($entryId !== null && $entry = AuditLog::query()->find($entryId)) {
            $entry->update(['properties' => $entry->properties->forget('failed')]);
        }
    }

    /** Longer for a command that waits for the guest than for one that acts at once. */
    private function ttl(PowerCommand $command): int
    {
        return self::TTL_SECONDS
            + (in_array($command, self::WAITING_COMMANDS, true) ? ProxmoxPowerClient::SHUTDOWN_TIMEOUT : 0);
    }

    /**
     * Record the Proxmox task the sent command spawned, so resolve() can watch
     * it to completion. A no-op if the lock is already gone (released on a send
     * failure, or expired) — there is nothing to attach to.
     *
     * With $isStartedAfter the task only stops the guest, and the action goes on
     * until it runs again.
     */
    public function attachTask(Server $server, ?string $upid, bool $isStartedAfter = false): void
    {
        $record = Cache::get($this->key($server));

        if (! $record) {
            return;
        }

        unset($record['finished_at']);

        Cache::put(
            $this->key($server),
            [...$record, 'upid' => $upid, 'is_started_after' => $isStartedAfter],
            $this->ttl($this->action($record)->command),
        );
    }

    /** Record the activity entry of the sent command, which is marked if its task fails. */
    public function attachEntry(Server $server, ?AuditLog $entry): void
    {
        $record = Cache::get($this->key($server));

        if (! $record || ! $entry) {
            return;
        }

        Cache::put($this->key($server), [...$record, 'entry' => $entry->id], $this->ttl($this->action($record)->command));

        $this->updateRestart($server, ['entry' => $entry->id]);
    }

    /** Whether a shutdown or a restart is in flight, which waits for the guest to shut down. */
    public function isWaiting(Server $server): bool
    {
        return in_array($this->pending($server)?->command, self::WAITING_COMMANDS, true);
    }

    /** Whether the command in flight stops the guest to start it again, and Convoy sends the start. */
    public function isStartedAfter(Server $server): bool
    {
        return (bool) (Cache::get($this->key($server))['is_started_after'] ?? false);
    }

    public function pending(Server $server): ?PendingPowerActionData
    {
        $record = Cache::get($this->key($server));

        return $record ? $this->action($record) : null;
    }

    /**
     * Reconcile the held lock against the Proxmox task the command spawned,
     * releasing it once that task has finished.
     *
     * Returns the action still in flight, or null once nothing is pending —
     * which is what the state endpoints hand back to the UI. A finished task
     * releases the lock whether it succeeded or failed: either way the attempt
     * is over, and a failed one (a shutdown the guest refused) should stop
     * reading as "in progress".
     *
     * A restart is the exception: Proxmox ends its task when the guest is off
     * and starts it again afterwards. With the guest's $state it stays in
     * flight until the guest runs again, so nobody is offered Start halfway.
     */
    public function resolve(Server $server, ?ServerStateData $state = null): ?PendingPowerActionData
    {
        $record = Cache::get($this->key($server));

        if (! $record) {
            return null;
        }

        $pending = $this->action($record);
        $upid = $record['upid'] ?? null;

        // No task to watch — a command that returned no UPID, or a record left
        // by an older release. The TTL is the only way out.
        if (! is_string($upid)) {
            return $pending;
        }

        try {
            $task = $this->activity->setNode($server->node)->getStatus($upid);
        } catch (\Throwable) {
            // Proxmox is unreachable or has already rotated the task out of its
            // log. Don't fail the state read over it — leave the lock in place
            // and let the TTL clear it.
            return $pending;
        }

        // Still running: keep the controls locked.
        if ($task->status === TaskStatus::RUNNING) {
            return $pending;
        }

        // Another command took the lock over while Proxmox was asked. That ends this
        // task, and says nothing about the action that is in flight now.
        if (($current = Cache::get($this->key($server))) && ($current['action'] ?? null) !== ($record['action'] ?? null)) {
            return $this->action($current);
        }

        $isStartedAfter = $pending->command === PowerCommand::RESTART || ($record['is_started_after'] ?? false);
        $isBack = true;

        if ($state !== null && $isStartedAfter && $this->succeeded($task)) {
            $isBack = $this->isRunningAgain($pending, $state);

            if (! $isBack && $this->isStartingAgain($server, $record)) {
                return $pending;
            }
        }

        // Finished (succeeded or failed): record the outcome for the UI to pick
        // up, then release so the controls unlock on the next poll.
        $this->recordResult($server, $pending, $task, $record['entry'] ?? null, $isBack);
        $this->release($server);

        return null;
    }

    /**
     * The state is read before the task, so "running" can still be the guest from
     * before. That one has been up for longer than the restart has been going on.
     */
    private function isRunningAgain(PendingPowerActionData $pending, ServerStateData $state): bool
    {
        return $state->powerState === PowerState::RUNNING
            && $state->uptime <= now()->diffInSeconds($pending->requestedAt, absolute: true) + 5;
    }

    /**
     * Whether a guest that shut down for a restart still has time to come back. Given
     * up after a while: Proxmox can refuse the start, and then Start has to be offered.
     *
     * @param  array<string, mixed>  $record
     */
    private function isStartingAgain(Server $server, array $record): bool
    {
        if (! isset($record['finished_at'])) {
            Cache::put(
                $this->key($server),
                [...$record, 'finished_at' => now()->getTimestamp()],
                self::START_AGAIN_SECONDS + self::RESULT_TTL_SECONDS,
            );

            return true;
        }

        return now()->getTimestamp() - $record['finished_at'] < self::START_AGAIN_SECONDS;
    }

    /**
     * The outcome of the most recently finished action, or null once it has
     * expired (or none has completed since the last acquire()).
     */
    public function result(Server $server): ?PowerActionResultData
    {
        $record = Cache::get($this->resultKey($server));

        return $record ? PowerActionResultData::from($record) : null;
    }

    public function release(Server $server): void
    {
        Cache::forget($this->key($server));
    }

    /**
     * Persist a finished task's outcome under the result key. `exitStatus` is
     * "OK"/"WARNINGS" on success and Proxmox's raw error string on failure; a
     * task that reports no exit status at all is treated as a plain success.
     *
     * A guest that isn't back after its restart makes it a failure without one.
     */
    private function recordResult(Server $server, PendingPowerActionData $pending, TaskData $task, ?int $entryId, bool $isBack): void
    {
        $exit = $task->exitStatus;

        $exitStatus = $exit instanceof TaskExitStatus ? $exit->value : $exit;
        $ok = $isBack && $this->succeeded($task);

        $result = new PowerActionResultData(
            command: $pending->command,
            requestedAt: $pending->requestedAt,
            ok: $ok,
            exitStatus: $isBack ? $exitStatus : null,
            timedOut: ! $this->succeeded($task) && $this->isShutdownTimeout($server, $pending, $task),
        );

        // Only a guest that Proxmox stopped waiting for is started later. After any
        // other outcome it stays the way it is.
        if (! $result->timedOut) {
            $this->forgetRestart($server);
        }

        Cache::put($this->resultKey($server), StoredData::toArray($result), self::RESULT_TTL_SECONDS);

        // The entry was written when the command was sent. Without this, one that
        // failed reads the same in Activity as one that worked.
        if (! $ok && $entryId !== null && $entry = AuditLog::query()->find($entryId)) {
            $entry->update(['properties' => $entry->properties->put('failed', true)]);
        }
    }

    /**
     * Whether a shutdown that failed did so because the guest took too long.
     *
     * It goes by the time the task took and not by what Proxmox says, which depends on how it asked
     * the guest: "VM quit/powerdown failed - got timeout" after the power button, and only "VM
     * quit/powerdown failed" with a guest agent, also when that failed at once.
     */
    private function isShutdownTimeout(Server $server, PendingPowerActionData $pending, TaskData $task): bool
    {
        $timeIsUp = ProxmoxPowerClient::SHUTDOWN_TIMEOUT - self::SHUTDOWN_MARGIN_SECONDS;

        if (! in_array($pending->command, self::WAITING_COMMANDS, true) || $pending->waitedSeconds < $timeIsUp) {
            return false;
        }

        // Nobody may have looked until now at a task that failed minutes ago.
        $seconds = $this->secondsTaken($server, $task);

        return $seconds === null
            ? ! is_string($task->exitStatus) || FailureCause::classify($task->exitStatus) !== FailureCause::GuestLocked
            : $seconds >= $timeIsUp;
    }

    /** How long a task that has ended took. Only the list of tasks says when one ended. */
    private function secondsTaken(Server $server, TaskData $task): ?int
    {
        $listed = rescue(
            fn () => $this->activity->setServer($server)->getTasks(limitRows: 100, source: 'all')
                ->first(fn (TaskData $other) => $other->uniqueProcessId === $task->uniqueProcessId),
            report: false,
        );

        return $listed?->endTime === null
            ? null
            : (int) $listed->startTime->diffInSeconds($listed->endTime, absolute: true);
    }

    private function succeeded(TaskData $task): bool
    {
        return in_array($task->exitStatus, [null, TaskExitStatus::OK, TaskExitStatus::WARNINGS], true);
    }

    /**
     * The action out of a cache record. Falls back to reading the record itself
     * as the action so a lock written by an older release — which stored the
     * bare action, with no wrapper around it — is still understood for the
     * minute it takes to expire.
     */
    private function action(array $record): PendingPowerActionData
    {
        $action = PendingPowerActionData::from($record['action'] ?? $record);
        $action->waitedSeconds = (int) now()->diffInSeconds($action->requestedAt, absolute: true);

        return $action;
    }
}
