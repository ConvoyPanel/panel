<?php

namespace App\Data\Admin\Settings;

use App\Settings\NameserverSettings;
use Spatie\LaravelData\Data;

/** The nameservers of new servers whose pool and node set none. */
class NameserverSettingsData extends Data
{
    public function __construct(
        /** @var list<string> */
        public array $ipv4,
        /** @var list<string> */
        public array $ipv6,
    ) {}

    public static function fromSettings(NameserverSettings $settings): self
    {
        return new self(ipv4: $settings->ipv4, ipv6: $settings->ipv6);
    }
}
