<?php

namespace App\Data\Anchor;

use Spatie\LaravelData\Data;

class AnchorEnrollmentData extends Data
{
    public function __construct(
        public string $token,
        public string $command,
        public string $expiresAt,
        /** The fingerprint of the key the command pins. */
        public string $panelKey,
        /**
         * The page showing the command didn't come over a connection a CA
         * vouches for, so the key in it is worth checking against
         * `convoy panel-key` on the panel's host.
         */
        public bool $checkPanelKey,
    ) {}
}
