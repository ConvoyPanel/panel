<?php

namespace App\Data\Node\Storage;

use Carbon\CarbonInterface;
use Spatie\LaravelData\Data;

class ISOData extends Data
{
    public function __construct(
        public string $fileName,
        public int $size,
        public CarbonInterface $createdAt,
    ) {}
}
