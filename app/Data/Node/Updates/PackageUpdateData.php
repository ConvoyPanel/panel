<?php

namespace App\Data\Node\Updates;

use Spatie\LaravelData\Data;

/** One package a node's repositories offer a newer version of. */
class PackageUpdateData extends Data
{
    public function __construct(
        public string $name,
        public string $newVersion,
    ) {}

    public static function fromRaw(array $raw): self
    {
        return new self(
            name: (string) $raw['Package'],
            newVersion: (string) $raw['Version'],
        );
    }
}
