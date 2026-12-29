<?php

namespace App\Data\Server\Firewall;

use App\Enums\Server\Firewall\FirewallLogLevel;
use App\Enums\Server\Firewall\RuleAction;
use App\Enums\Server\Firewall\RuleDirection;
use Spatie\LaravelData\Data;

/**
 * One rule of a firewall policy, in the order Proxmox checks them.
 */
class FirewallPolicyRuleData extends Data
{
    public function __construct(
        public RuleDirection $direction,
        public RuleAction $action,
        public bool $isEnabled,
        public ?string $macro,
        public ?string $protocol,
        public ?string $sourceAddress,
        public ?string $destinationAddress,
        public ?string $sourcePort,
        public ?string $destinationPort,
        public ?string $icmpType,
        public ?FirewallLogLevel $logLevel,
        public ?string $comment,
    ) {}

    /**
     * @param  array<string, mixed>  $rule  one entry of a policy's `rules`
     */
    public static function fromRule(array $rule): self
    {
        $text = fn (string $key): ?string => isset($rule[$key]) && $rule[$key] !== '' ? (string) $rule[$key] : null;

        return new self(
            direction: RuleDirection::from($rule['direction']),
            action: RuleAction::from($rule['action']),
            isEnabled: (bool) ($rule['enabled'] ?? true),
            macro: $text('macro'),
            protocol: $text('protocol'),
            sourceAddress: $text('source_address'),
            destinationAddress: $text('destination_address'),
            sourcePort: $text('source_port'),
            destinationPort: $text('destination_port'),
            icmpType: $text('icmp_type'),
            logLevel: ($level = $text('log_level')) ? FirewallLogLevel::from($level) : null,
            comment: $text('comment'),
        );
    }
}
