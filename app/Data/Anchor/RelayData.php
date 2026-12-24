<?php

namespace App\Data\Anchor;

use App\Enums\Anchor\AnchorCompatibility;
use App\Enums\Anchor\PanelKeyStatus;
use App\Enums\Anchor\PanelTlsMode;
use App\Models\Relay;
use App\Support\Anchor\AnchorProtocol;
use Spatie\LaravelData\Attributes\MapInputName;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Mappers\SnakeCaseMapper;

#[MapInputName(SnakeCaseMapper::class)]
class RelayData extends Data
{
    /** @param array<int, string> $capabilities */
    public function __construct(
        public int $id,
        public string $uuid,
        public string $name,
        public ?string $publicUrl,
        public ?string $panelUrlOverride,
        /** The override cascade already resolved -- what the relay is actually told to call. */
        public string $panelUrl,
        /** The nodes whose consoles go through it, which for the default one are also those without a relay of their own. */
        public int $nodesCount,
        public ?string $enrollmentExpiresAt,
        public ?string $enrolledAt,
        public ?string $lastSeenAt,
        public ?string $version,
        public ?int $protocolMin,
        public ?int $protocolMax,
        public int $panelProtocolVersion,
        public array $capabilities,
        public AnchorCompatibility $compatibility,
        /** Ships with the panel; its addresses follow the panel's own. */
        public bool $bundled,
        /** Whether consoles for nodes without a relay of their own go through this one. */
        public bool $isDefault,
        /** Null when the relay predates settings delivered by the panel. */
        public ?bool $settingsApplied,
        /** @var array{revision: string, message: string}|null */
        public ?array $configError,
        /** Which of the panel's keys the relay has pinned. Null until it enrolls. */
        public ?PanelKeyStatus $panelKeyStatus,
        /** How the relay's last connection to the panel was verified. Null until it reports it. */
        public ?PanelTlsMode $panelTlsMode,
        /** What pins the panel's key on the relay's host, when it has none or one the panel no longer holds. */
        public ?string $panelKeyCommand,
    ) {}

    public static function fromModel(Relay $relay): self
    {
        return new self(
            id: $relay->id,
            uuid: $relay->uuid,
            name: $relay->name,
            publicUrl: $relay->anchorPublicUrl(),
            panelUrlOverride: $relay->anchorPanelUrlOverride(),
            panelUrl: $relay->anchorPanelUrl(),
            nodesCount: $relay->usedByCount(),
            enrollmentExpiresAt: $relay->enrollment_expires_at?->toIso8601String(),
            enrolledAt: $relay->enrolled_at?->toIso8601String(),
            lastSeenAt: $relay->last_seen_at?->toIso8601String(),
            version: $relay->version,
            protocolMin: $relay->protocol_min,
            protocolMax: $relay->protocol_max,
            panelProtocolVersion: AnchorProtocol::VERSION,
            capabilities: $relay->capabilities ?? [],
            compatibility: $relay->anchorCompatibility(),
            bundled: $relay->bundled,
            isDefault: $relay->isDefault(),
            settingsApplied: $relay->anchorSettingsApplied(),
            configError: $relay->anchorConfigError(),
            panelKeyStatus: $relay->anchorPanelKeyStatus(),
            panelTlsMode: $relay->panel_tls_mode,
            panelKeyCommand: $relay->anchorPanelKeyCommand(),
        );
    }
}
