<?php

namespace App\Data\Admin;

use App\Enums\Admin\UpdateNoticeKind;
use Spatie\LaravelData\Data;

/** An update the dashboard tells an admin about, until they dismiss it. */
class UpdateNoticeData extends Data
{
    public function __construct(
        public UpdateNoticeKind $kind,
        /** The newest version there is. Dismissing the notice hides it until a newer one. */
        public string $version,
        /** What the panel runs, for its own notice. Null on the others. */
        public ?string $currentVersion,
        /** @var list<OutdatedNodeData> the nodes with this update, by name */
        public array $nodes,
    ) {}
}
