<?php

namespace App\Services\Anchor;

use App\Enums\Node\ConnectionErrorCode;
use App\Models\Node;

/** Which address reached a node's agent, and what every address tried said. */
final readonly class AgentAddressCheck
{
    /**
     * @param  list<AgentAddressAttempt>  $attempts  in the order they were tried
     */
    public function __construct(
        /** The address that answered, or null when none did. */
        public ?string $address,
        /** The CA the agent was verified with, or null for the system trust store. */
        public ?string $ca,
        public array $attempts,
    ) {}

    public function reached(): bool
    {
        return $this->address !== null;
    }

    /** What the node's status says when no address answered. */
    public function failure(): string
    {
        $tried = implode('; ', array_map(fn (AgentAddressAttempt $attempt): string => $attempt->describe(), $this->attempts));

        return "Convoy couldn't reach the agent: {$tried}.";
    }

    /** The failure at the address the node keeps, the last one tried. */
    public function failureCode(): ?ConnectionErrorCode
    {
        return $this->attempts === [] ? null : $this->attempts[array_key_last($this->attempts)]->code;
    }

    /** The next step when no address answered. */
    public function hint(): ?string
    {
        if ($this->reached()) {
            return null;
        }

        foreach ($this->attempts as $attempt) {
            if ($attempt->code === ConnectionErrorCode::CERTIFICATE_EXPIRED) {
                return "Renew the node's certificate with `pvecm updatecerts --force`, then restart pveproxy.";
            }

            if ($attempt->code === ConnectionErrorCode::TLS_ERROR) {
                return "Check the certificate Proxmox serves on port 8006, or set Address on the node's Settings page in Convoy to another of its addresses.";
            }
        }

        // Address and not the Connectivity card's agent address, which is for a
        // proxy: it drops the cluster CA the agent's certificate is checked with.
        return 'Allow port '.Node::AGENT_PORT." from Convoy to this node. If Convoy reaches this node over a VPN such as Tailscale, set Address on the node's Settings page in Convoy to its VPN address. Use the IP address if Convoy's host can't resolve the VPN name.";
    }

    /**
     * What `anchor enroll` prints the result from.
     *
     * @return array{address: string|null, attempts: list<array{address: string, error: string|null}>, hint: string|null}
     */
    public function toResponse(): array
    {
        return [
            'address' => $this->address,
            'attempts' => array_map(fn (AgentAddressAttempt $attempt): array => [
                'address' => $attempt->address,
                'error' => $attempt->error,
            ], $this->attempts),
            'hint' => $this->hint(),
        ];
    }
}
