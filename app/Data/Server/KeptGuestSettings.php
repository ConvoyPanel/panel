<?php

namespace App\Data\Server;

/** What a rebuild carries over from the old guest, which only exists in its cloud-init config. */
final readonly class KeptGuestSettings
{
    /**
     * @param  ?string  $sshKeys  Newline-separated public keys.
     * @param  list<string>  $nameservers
     */
    public function __construct(
        public ?string $sshKeys = null,
        public array $nameservers = [],
    ) {}

    /** @return list<string> */
    public function sshKeyLines(): array
    {
        return array_values(array_filter(array_map(trim(...), explode("\n", (string) $this->sshKeys)), filled(...)));
    }
}
