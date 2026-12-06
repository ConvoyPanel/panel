<?php

namespace App\Data\Server;

use App\Enums\ImageIcon;
use App\Models\ImageDefinition;
use App\Services\Images\OsProfiles;
use Spatie\LaravelData\Data;

/**
 * The image a server was last installed from, as a server list shows it: the
 * image's name and its group's OS logo.
 */
class ServerImageData extends Data
{
    public function __construct(
        public string $uuid,
        public string $name,
        public ?ImageIcon $icon,
        /** Its guest's password belongs to Administrator and follows Windows' rules. */
        public bool $isWindows,
    ) {}

    public static function fromModel(ImageDefinition $definition): self
    {
        return new self(
            uuid: $definition->uuid,
            name: $definition->name,
            icon: ImageIcon::tryFrom((string) $definition->group?->icon),
            isWindows: OsProfiles::isWindows($definition->ostype),
        );
    }
}
