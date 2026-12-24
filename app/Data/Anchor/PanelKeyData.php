<?php

namespace App\Data\Anchor;

use App\Services\Anchor\PanelIdentity;
use App\Services\Anchor\PanelKeyInstallations;
use App\Services\Anchor\VouchedCertificates;
use App\Support\OpenApi\Unwrapped;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\DataCollection;

/** The panel's identity key, as Settings → Anchor shows it. */
class PanelKeyData extends Data
{
    public function __construct(
        /** The key enrollment commands pin: the new one during a rotation. */
        public string $fingerprint,
        /** Pins the key on a node or relay that is already enrolled. */
        public string $pinCommand,
        /** The page didn't come over a connection a CA vouches for: check the key with `convoy panel-key`. */
        public bool $checkPanelKey,
        /** The key a rotation is moving installations off. Null when none is pending. */
        public ?string $previousFingerprint,
        public ?string $rotationStartedAt,
        /** @var DataCollection<int, PanelKeyInstallationData> Every enrolled node, then every enrolled relay. */
        #[Unwrapped]
        public DataCollection $installations,
    ) {}

    public static function fromIdentity(
        PanelIdentity $identity,
        PanelKeyInstallations $installations,
        VouchedCertificates $certificates,
    ): self {
        $rotating = $identity->rotating();

        return new self(
            fingerprint: $identity->fingerprint(),
            pinCommand: $identity->pinCommand(),
            checkPanelKey: ! $certificates->panelIsCaVerified(),
            previousFingerprint: $rotating ? $identity->current()->fingerprint() : null,
            rotationStartedAt: $rotating
                ? now()->setTimestamp($identity->rotationIssuedAt())->toIso8601String()
                : null,
            installations: PanelKeyInstallationData::collect(
                $installations->all()->map(PanelKeyInstallationData::fromInstallation(...))->values(),
                DataCollection::class,
            )->withoutWrapping(),
        );
    }
}
