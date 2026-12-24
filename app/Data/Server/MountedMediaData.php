<?php

namespace App\Data\Server;

use App\Enums\Server\MediaMountState;
use Spatie\LaravelData\Attributes\Hidden;
use Spatie\LaravelData\Data;

/** A CD drive with an ISO in it. The ISO needn't be in the library any more. */
class MountedMediaData extends Data
{
    public function __construct(
        /** The bus slot, `ide2`. What it's ejected by. */
        public string $drive,
        /** The library's name for it, or the file's when the library doesn't have it. */
        public string $name,
        public int $size,
        public MediaMountState $state,
        #[Hidden]
        public string $volume,
    ) {}
}
