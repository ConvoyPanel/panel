<?php

namespace App\Data\Server;

use Spatie\LaravelData\Attributes\MapInputName;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Mappers\SnakeCaseMapper;

/** One extra data disk of a preset. */
#[MapInputName(SnakeCaseMapper::class)]
class ServerPresetDiskData extends Data
{
    public function __construct(
        public int $storageId,
        /** Bytes. */
        public int $size,
    ) {}
}
