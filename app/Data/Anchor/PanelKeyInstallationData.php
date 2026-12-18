<?php

namespace App\Data\Anchor;

use App\Enums\Anchor\AnchorMode;
use App\Enums\Anchor\PanelKeyStatus;
use App\Enums\Anchor\PanelTlsMode;
use App\Models\Node;
use App\Models\Relay;
use Spatie\LaravelData\Data;

/** A node or relay, and which of the panel's keys it has pinned. */
class PanelKeyInstallationData extends Data
{
    public function __construct(
        /** `agent` for a node, `relay` for a relay. */
        public AnchorMode $mode,
        public int $id,
        public string $name,
        public PanelKeyStatus $keyStatus,
        public ?PanelTlsMode $tlsMode,
    ) {}

    public static function fromInstallation(Node|Relay $installation): self
    {
        return new self(
            mode: $installation->anchorMode(),
            id: $installation->id,
            name: $installation->anchorName(),
            keyStatus: $installation->anchorPanelKeyStatus() ?? PanelKeyStatus::NONE,
            tlsMode: $installation->anchorPanelTlsMode(),
        );
    }
}
