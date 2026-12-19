<?php

namespace App\Data\Provisioner;

use App\Models\ImageDefinition;
use Spatie\LaravelData\Data;

/**
 * One image, as the provisioner's image list shows it: whether it runs the
 * provisioner, and whether it could.
 */
class ProvisionerImageData extends Data
{
    public function __construct(
        public string $uuid,
        public string $name,
        public string $imageGroupUuid,
        public string $imageGroupName,
        public string $ostype,
        /** Whether this image runs the provisioner. */
        public bool $attached,
        /** How many provisioners the image runs, this one included. */
        public int $provisionerCount,
    ) {}

    public static function fromImage(ImageDefinition $image, int $provisionerId): self
    {
        return new self(
            uuid: $image->uuid,
            name: $image->name,
            imageGroupUuid: $image->group->uuid,
            imageGroupName: $image->group->name,
            ostype: $image->ostype,
            attached: $image->provisioners->contains('id', $provisionerId),
            provisionerCount: $image->provisioners->count(),
        );
    }
}
