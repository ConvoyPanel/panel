<?php

namespace App\Services\Anchor;

use App\Enums\Node\ConnectionErrorCode;

/** One address the panel tried for a node's agent, and why it failed if it did. */
final readonly class AgentAddressAttempt
{
    public function __construct(
        public string $address,
        /** Written to follow the address: "pve-07 didn't resolve". Null when it answered. */
        public ?string $error = null,
        public ?ConnectionErrorCode $code = null,
    ) {}

    public function reached(): bool
    {
        return $this->error === null;
    }

    public function describe(): string
    {
        return $this->address.' '.($this->error ?? 'answered');
    }
}
