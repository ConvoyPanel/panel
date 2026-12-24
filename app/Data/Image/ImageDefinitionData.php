<?php

namespace App\Data\Image;

use App\Data\Provisioner\ProvisionerFieldData;
use App\Data\Transformers\JsonObjectTransformer;
use App\Models\ImageDefinition;
use App\Models\Provisioner;
use App\Support\OpenApi\Unwrapped;
use Spatie\LaravelData\Attributes\LoadRelation;
use Spatie\LaravelData\Attributes\MapInputName;
use Spatie\LaravelData\Attributes\WithTransformer;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\DataCollection;
use Spatie\LaravelData\Lazy;
use Spatie\LaravelData\Mappers\SnakeCaseMapper;

#[MapInputName(SnakeCaseMapper::class)]
class ImageDefinitionData extends Data
{
    public function __construct(
        public string $uuid,
        public string $imageGroupUuid,
        public string $name,
        /** The catalog entry this was imported from, if it was. */
        public ?string $registrySlug,
        public ?string $description,
        public bool $isAdminOnly,
        /** Lower first within its group; ties sort by name. */
        public int $sortOrder,
        public string $ostype,
        /**
         * What the admin has actually overridden. Sent alongside the effective
         * map so the form can show which fields are inherited and which are
         * theirs -- clearing one has to mean "inherit again", not "set empty".
         *
         * @var array<string, mixed>
         */
        #[WithTransformer(JsonObjectTransformer::class)]
        public array $hardware,
        /** @var array<string, mixed> The overlay resolved over the OS default: what `qm create` receives. */
        #[WithTransformer(JsonObjectTransformer::class)]
        public array $effectiveHardware,
        /**
         * The provisioners a server built from this image runs, in order.
         *
         * @var list<string>
         */
        public array $provisionerUuids,
        /**
         * What deploying this image asks for: every provisioner's fields, one per key.
         *
         * @var DataCollection<int, ProvisionerFieldData>
         */
        #[Unwrapped]
        public DataCollection $provisionerFields,
        /** The newest active version, or null when none has been added yet. */
        public ?ImageVersionData $latestVersion,
        #[LoadRelation]
        /** @var Lazy|DataCollection<int, ImageVersionData> */
        public Lazy|DataCollection $versions,
    ) {}

    public static function fromModel(ImageDefinition $definition): self
    {
        $latest = $definition->relationLoaded('versions')
            ? $definition->versions->where('is_active', true)->sortByDesc(
                fn ($v) => [$v->version_major, $v->version_minor, $v->version_patch],
            )->first()
            : $definition->latestVersion();

        return new self(
            uuid: $definition->uuid,
            imageGroupUuid: $definition->group->uuid,
            name: $definition->name,
            registrySlug: $definition->registry_slug,
            description: $definition->description,
            isAdminOnly: (bool) $definition->is_admin_only,
            sortOrder: (int) ($definition->sort_order ?? 0),
            ostype: $definition->ostype,
            hardware: $definition->hardware ?? [],
            effectiveHardware: $definition->effectiveHardware(),
            provisionerUuids: $definition->provisioners->map(fn (Provisioner $provisioner) => $provisioner->uuid)->values()->all(),
            // Unwrapped: see StorageConsumersData.
            provisionerFields: ProvisionerFieldData::collect($definition->provisionerFields(), DataCollection::class)
                ->withoutWrapping(),
            latestVersion: $latest ? ImageVersionData::fromModel($latest) : null,
            versions: Lazy::whenLoaded(
                'versions',
                $definition,
                fn () => ImageVersionData::collect($definition->versions, DataCollection::class),
            ),
        );
    }
}
