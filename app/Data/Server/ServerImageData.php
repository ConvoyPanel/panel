<?php

namespace App\Data\Server;

use App\Enums\ImageIcon;
use App\Models\ImageDefinition;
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
    ) {}

    public static function fromModel(ImageDefinition $definition): self
    {
        return new self(
            uuid: $definition->uuid,
            name: $definition->name,
            icon: ImageIcon::tryFrom((string) $definition->group?->icon),
        );
    }
}
