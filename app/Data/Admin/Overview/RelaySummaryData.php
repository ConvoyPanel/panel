<?php

namespace App\Data\Admin\Overview;

use App\Enums\Anchor\PanelKeyStatus;
use App\Enums\Anchor\PanelTlsMode;
use Spatie\LaravelData\Data;

/** Per-relay row of the overview: what Needs attention flags about its link to the panel. */
class RelaySummaryData extends Data
{
    public function __construct(
        public int $id,
        public string $name,
        /** Runs beside the panel and reaches it inside the stack, over plain HTTP. */
        public bool $bundled,
        /** How its last connection to the panel was verified. Null until it reports it. */
        public ?PanelTlsMode $panelTlsMode,
        /** Which of the panel's keys it has pinned. Null until it enrolls. */
        public ?PanelKeyStatus $panelKeyStatus,
    ) {}
}
