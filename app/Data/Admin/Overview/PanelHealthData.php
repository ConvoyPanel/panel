<?php

namespace App\Data\Admin\Overview;

use Carbon\CarbonImmutable;
use Spatie\LaravelData\Data;

/** The machine the panel runs on, and how requests reach it. */
class PanelHealthData extends Data
{
    public function __construct(
        /** Of the file system with the panel's storage, 0 to 100. Null when it can't be read. */
        public ?float $diskPercent,
        /** Bytes left on it. */
        public ?int $diskFree,
        /** When the admin's own certificate expires. Null without one: the panel renews its own. */
        public ?CarbonImmutable $certificateExpiresAt,
        /** The proxy this request came through, when TRUSTED_PROXIES doesn't have it. */
        public ?string $untrustedProxy,
    ) {}
}
