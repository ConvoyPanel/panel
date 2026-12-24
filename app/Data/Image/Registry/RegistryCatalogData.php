<?php

namespace App\Data\Image\Registry;

use Spatie\LaravelData\Data;

/**
 * A published catalog, as the admin area browses it.
 *
 * Not a stored entity: this is the decoded result of one fetch, cached for
 * minutes and thrown away. Nothing in the panel subscribes to a catalog, and
 * an import copies an entry rather than linking to one.
 */
class RegistryCatalogData extends Data
{
    public function __construct(
        public string $url,
        public string $name,
        public ?string $description,
        public ?string $generatedAt,
        /** @var array<int, RegistryGroupData> */
        public array $groups,
    ) {}
}
