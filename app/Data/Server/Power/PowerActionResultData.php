<?php

namespace App\Data\Server\Power;

use App\Enums\Server\FailureCause;
use App\Enums\Server\PowerCommand;
use App\Support\Viewer;
use Spatie\LaravelData\Data;

/**
 * The outcome of the most recently finished power action, exposed on the server
 * state response for the short window after it completes so the UI can resolve
 * its in-progress toast into a success or failure message.
 *
 * `requestedAt` mirrors the value from the PendingPowerActionData the action was
 * held under, so the frontend can correlate this result with the specific action
 * it was showing as pending and ignore a stale result left by an earlier one.
 *
 * `exitStatus` is Proxmox's raw task exit string when the task failed (e.g. a
 * shutdown the guest refused), and normalized to the enum value
 * ("OK"/"WARNINGS") on success. The raw one is for staff; `errorReason` says
 * the same to anyone. Neither is set for a restart whose guest stayed off.
 *
 * `timedOut` says that the guest was asked to shut down and hadn't when Proxmox stopped waiting.
 * It can still stop later. If it was a restart, it's started again then.
 */
class PowerActionResultData extends Data
{
    public function __construct(
        public PowerCommand $command,
        public string $requestedAt,
        public bool $ok,
        public ?string $exitStatus,
        public bool $timedOut = false,
        public ?string $errorReason = null,
    ) {}

    /** As the viewer of the request gets it. */
    public function forViewer(): self
    {
        $failed = ! $this->ok && $this->exitStatus !== null;

        return new self(
            command: $this->command,
            requestedAt: $this->requestedAt,
            ok: $this->ok,
            exitStatus: $failed && ! Viewer::isStaff() ? null : $this->exitStatus,
            timedOut: $this->timedOut,
            errorReason: $failed && ! $this->timedOut ? FailureCause::classify($this->exitStatus)->summary() : null,
        );
    }
}
