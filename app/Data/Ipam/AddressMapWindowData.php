<?php

namespace App\Data\Ipam;

use Spatie\LaravelData\Attributes\MapInputName;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Mappers\SnakeCaseMapper;

/** Which part of a block the map shows, when the block is too large to draw whole. */
#[MapInputName(SnakeCaseMapper::class)]
class AddressMapWindowData extends Data
{
    public function __construct(
        /** The first address of the part before this one, or null at the start of the block. */
        public ?string $previous,
        /** The first address of the part after this one, or null at the end of the block. */
        public ?string $next,
        /** @var array<int, string> The first address of the lowest few parts with something assigned or reserved in them. */
        public array $inUse,
    ) {}
}
