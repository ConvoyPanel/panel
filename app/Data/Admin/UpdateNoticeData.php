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
        /** Set on Anchor's while nodes run a version that doesn't check the panel's replies. */
        public bool $isSecurityUpdate,
        /** @var list<OutdatedNodeData> the nodes it is for, by name. Of a security update, those that need it for that. */
        public array $nodes,
    ) {}
}
