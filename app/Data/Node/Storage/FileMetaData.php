<?php

namespace App\Data\Node\Storage;

use Spatie\LaravelData\Data;

class FileMetaData extends Data
{
    public function __construct(
        public string $fileName,
        /** Null when the web server doesn't say, as with the size. */
        public ?string $mimeType,
        public ?int $size,
    ) {}
}
