<?php

namespace App\Data\Server\Import;

use Spatie\LaravelData\Data;

class ImportableGuestListData extends Data
{
    public function __construct(
        /** @var array<int, ImportableGuestData> */
        public readonly array $guests,
        /**
         * Scopes that couldn't be asked. The list is incomplete while this is
         * non-empty, and the page has to say so: an empty list and an
         * unanswered question look the same otherwise.
         *
         * @var array<int, UnreachableScopeData>
         */
        public readonly array $unreachable,
        /** Containers on the same nodes. Convoy only imports virtual machines. */
        public readonly int $containerCount = 0,
    ) {}
}
