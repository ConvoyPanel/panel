<?php

namespace App\Data\Ipam;

use Spatie\LaravelData\Attributes\MapInputName;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Mappers\SnakeCaseMapper;

/**
 * A block's units in address order, so the UI can draw the address space rather than paginate it.
 *
 * A block of up to MAX_UNITS is drawn whole. A larger one, which is any ordinary IPv6 block, is
 * drawn WINDOW_UNITS at a time, and `window` says where that part sits.
 */
#[MapInputName(SnakeCaseMapper::class)]
class AddressMapData extends Data
{
    /**
     * Above this the grid stops being a picture — a /19 of /32s is already 8,192 cells, past what
     * fits on screen at a legible size.
     */
    public const MAX_UNITS = 4096;

    /** 2^WINDOW_BITS units to a part, so each part is a subnet of its own. */
    public const WINDOW_BITS = 8;

    public const WINDOW_UNITS = 1 << self::WINDOW_BITS;

    public function __construct(
        /** Null when the whole block is drawn. */
        public ?AddressMapWindowData $window,
        /** The lowest free address, whether or not it's among `units`. Null when the block is full. */
        public ?string $nextFree,
        /** @var array<int, AddressMapUnitData> */
        public array $units,
        /** @var array<int, AddressMapUnitData>|null What `find` matched, which can reach past `units`. Null when nothing was asked for. */
        public ?array $match,
    ) {}
}
