<?php

namespace App\Data\Server\Proxmox\Firewall;

use App\Enums\Server\Firewall\FirewallLogLevel;
use App\Enums\Server\Firewall\FirewallPolicy;
use Illuminate\Support\Arr;
use Spatie\LaravelData\Data;

/**
 * A server's firewall-wide settings.
 *
 * Proxmox omits unset options from the response entirely rather than returning
 * them as null, so every field here resolves Proxmox's own default. For a
 * guest that is DROP inbound and ACCEPT outbound (`PVE::Firewall`, `policy_in
 * || 'DROP'`). Convoy writes both policies when it builds a server, so a
 * missing one is an older server or one changed outside Convoy.
 */
class FirewallOptionsData extends Data
{
    public function __construct(
        /** Whether the firewall is enforced at all. Convoy-managed. */
        public bool $isEnabled,

        /** Anti-spoof IP filtering. Convoy-managed; shown read-only. */
        public bool $hasIpFilter,

        public FirewallPolicy $inboundPolicy,

        public FirewallPolicy $outboundPolicy,

        public FirewallLogLevel $inboundLogLevel,

        public FirewallLogLevel $outboundLogLevel,

        /**
         * Hash of the firewall config as read. Sent back on a write so Proxmox
         * rejects it if anything changed in between; without it two operators
         * editing at once silently overwrite each other.
         */
        public ?string $digest,

        /**
         * Whether Proxmox enforces guest firewalls on this server's node: the
         * datacenter firewall is on. Null when Convoy hasn't checked yet.
         */
        public ?bool $isEnforced = null,
    ) {}

    public static function fromRaw(array $raw): self
    {
        return new self(
            // Unlike the rule-level field of the same name, this one is a
            // boolean in the PVE schema. It still arrives as 0/1 over JSON.
            isEnabled: (bool) Arr::get($raw, 'enable', false),
            hasIpFilter: (bool) Arr::get($raw, 'ipfilter', false),
            inboundPolicy: FirewallPolicy::from(Arr::get($raw, 'policy_in') ?: FirewallPolicy::Drop->value),
            outboundPolicy: FirewallPolicy::from(Arr::get($raw, 'policy_out') ?: FirewallPolicy::Accept->value),
            inboundLogLevel: FirewallLogLevel::from(Arr::get($raw, 'log_level_in') ?: FirewallLogLevel::NoLog->value),
            outboundLogLevel: FirewallLogLevel::from(Arr::get($raw, 'log_level_out') ?: FirewallLogLevel::NoLog->value),
            digest: Arr::get($raw, 'digest'),
        );
    }

    /**
     * What a user can set, to tell whether a save changed anything.
     *
     * @return list<string>
     */
    public function settings(): array
    {
        return [
            $this->inboundPolicy->value,
            $this->outboundPolicy->value,
            $this->inboundLogLevel->value,
            $this->outboundLogLevel->value,
        ];
    }
}
