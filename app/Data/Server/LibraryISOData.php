<?php

namespace App\Data\Server;

use App\Enums\Server\MediaMountState;
use App\Models\ISO;
use Spatie\LaravelData\Data;

/** An ISO of the library, as one server can use it. */
class LibraryISOData extends Data
{
    public function __construct(
        public string $uuid,
        public string $name,
        public int $size,
        public bool $isAdminOnly,
        /** In one of the server's drives, or in one it gets at its next restart. */
        public bool $mounted,
        /** Null when nobody has mounted it. */
        public ?MediaMountState $state,
        /** Why the mount failed. Only for administrators, as it can name the link. */
        public ?string $error,
    ) {}

    public static function fromModel(ISO $iso, ?MediaMountState $state, ?string $error = null): self
    {
        return new self(
            uuid: $iso->uuid,
            name: $iso->name,
            size: (int) $iso->size,
            isAdminOnly: $iso->is_admin_only,
            mounted: in_array($state, [MediaMountState::MOUNTED, MediaMountState::AT_RESTART], true),
            state: $state,
            error: $error,
        );
    }
}
