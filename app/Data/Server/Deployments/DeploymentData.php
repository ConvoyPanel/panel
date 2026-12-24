<?php

namespace App\Data\Server\Deployments;

use App\Data\Image\ImageDefinitionData;
use App\Enums\Server\DeploymentStatus;
use App\Enums\Server\DeploymentType;
use App\Models\Deployment;
use App\Models\SystemActor;
use App\Models\User;
use App\Services\Servers\MigrationCancellationService;
use App\Services\Servers\RebuildCancellationService;
use App\Services\Servers\UnfinishedMigrationService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Spatie\LaravelData\Attributes\LoadRelation;
use Spatie\LaravelData\Attributes\MapInputName;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\DataCollection;
use Spatie\LaravelData\Lazy;
use Spatie\LaravelData\Mappers\SnakeCaseMapper;

#[MapInputName(SnakeCaseMapper::class)]
class DeploymentData extends Data
{
    public function __construct(
        public int $id,
        public int $serverId,
        public ?int $imageDefinitionId,
        public ?int $imageVersionId,
        public DeploymentStatus $status,
        public DeploymentType $type,
        public bool $shouldStartOnCompletion,
        public CarbonImmutable $requestedAt,
        public ?CarbonImmutable $completedAt,
        /**
         * Whether it can still be canceled: a migration until it deletes the old VM, a rebuild while
         * it downloads its image.
         */
        public bool $isCancelable,
        /** It was canceled, and is being undone. */
        public bool $isCanceling,
        /** Whether it is a migration that failed on its new node, whose steps that are left can be tried again. */
        public bool $isResumable,
        #[LoadRelation]
        public Lazy|ImageDefinitionData|null $image,
        #[LoadRelation]
        /** @var Lazy|DataCollection<int, DeploymentStepData> */
        public Lazy|DataCollection $steps,
        /** What a failed install was started with, for someone who may start it again. */
        public ?InstallSettingsData $settings = null,
        /** What a restore restored. */
        public ?string $backupName = null,
    ) {}

    public static function fromModel(Deployment $deployment): self
    {
        return new self(
            id: $deployment->id,
            serverId: $deployment->server_id,
            imageDefinitionId: $deployment->image_definition_id,
            imageVersionId: $deployment->image_version_id,
            status: $deployment->status,
            type: $deployment->type,
            shouldStartOnCompletion: (bool) $deployment->should_start_on_completion,
            requestedAt: CarbonImmutable::parse($deployment->requested_at),
            completedAt: $deployment->completed_at
                ? CarbonImmutable::parse($deployment->completed_at)
                : null,
            isCancelable: ! $deployment->isCancelRequested()
                && (app(MigrationCancellationService::class)->isCancelable($deployment)
                    || app(RebuildCancellationService::class)->isCancelable($deployment)),
            isCanceling: $deployment->isCancelRequested() && ! $deployment->status->isTerminal(),
            isResumable: UnfinishedMigrationService::isResumable($deployment),
            image: Lazy::whenLoaded(
                'imageDefinition',
                $deployment,
                fn () => $deployment->imageDefinition
                    ? ImageDefinitionData::from($deployment->imageDefinition)
                    : null,
            ),
            steps: Lazy::whenLoaded(
                'steps',
                $deployment,
                fn () => DeploymentStepData::collect(
                    $deployment->steps,
                    DataCollection::class,
                ),
            ),
            settings: self::settingsFor($deployment),
            backupName: $deployment->context['backup']['name'] ?? null,
        );
    }

    /** Only for a failed install, and somebody who may start it again. */
    private static function settingsFor(Deployment $deployment): ?InstallSettingsData
    {
        /** @var User|SystemActor|null $viewer */
        $viewer = Auth::user();

        return $deployment->status === DeploymentStatus::FAILED
            && $viewer instanceof User
            && $viewer->can('reinstall', $deployment->server)
                ? InstallSettingsData::fromDeployment($deployment, $viewer)
                : null;
    }
}
