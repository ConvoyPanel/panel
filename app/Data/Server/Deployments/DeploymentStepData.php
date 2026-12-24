<?php

namespace App\Data\Server\Deployments;

use App\Enums\Server\DeploymentStatus;
use App\Enums\Server\FailureCause;
use App\Enums\Server\ProgressMode;
use App\Models\DeploymentStep;
use App\Support\FailureReason;
use App\Support\Viewer;
use Carbon\CarbonImmutable;
use Spatie\LaravelData\Attributes\MapInputName;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Mappers\SnakeCaseMapper;

#[MapInputName(SnakeCaseMapper::class)]
class DeploymentStepData extends Data
{
    public function __construct(
        public int $id,
        public string $name,
        public DeploymentStatus $status,
        public ProgressMode $progressMode,
        public int $sequence,
        public ?int $progressCurrent,
        public ?int $progressTotal,
        public ?CarbonImmutable $startedAt,
        public ?CarbonImmutable $completedAt,
        /** Why the step failed, for anyone who can see the step. */
        public ?FailureCause $errorCode,
        /** The cause as a sentence that names nothing on the node. */
        public ?string $errorReason,
        /** Proxmox's or Anchor's own words, cleaned. Staff only. */
        public ?string $errorMessage,
        /** Set while the step waits for a node that isn't answering. */
        public ?StepWaitData $wait,
    ) {}

    public static function fromModel(DeploymentStep $step): self
    {
        $failed = $step->status === DeploymentStatus::FAILED;

        // Cleaned again on the way out: a step that failed before messages
        // were cleaned when they were stored may still hold a raw one.
        $message = $failed ? FailureReason::clean($step->error_message) : null;
        $cause = $failed ? FailureReason::cause($step->error_code, $step->error_message) : null;

        return new self(
            id: $step->id,
            name: $step->name,
            status: $step->status,
            progressMode: $step->progress_mode,
            sequence: $step->sequence,
            progressCurrent: $step->progress_current,
            progressTotal: $step->progress_total,
            startedAt: $step->started_at
                ? CarbonImmutable::parse($step->started_at)
                : null,
            completedAt: $step->completed_at
                ? CarbonImmutable::parse($step->completed_at)
                : null,
            errorCode: $cause,
            errorReason: $cause === null ? null : FailureReason::sentence($cause, $step->name, hasStarted: $step->task_upid !== null || isset($step->deployment->context['restore_requested_at'])),
            errorMessage: Viewer::isStaff() ? $message : null,
            wait: StepWaitData::fromStep($step, Viewer::isStaff()),
        );
    }
}
