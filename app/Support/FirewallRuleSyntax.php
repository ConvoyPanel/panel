<?php

namespace App\Support;

/**
 * What Proxmox takes in a firewall rule's protocol, port and address fields.
 *
 * It checks these itself, but a policy reaches Proxmox after its request has
 * been answered, where a refusal comes too late to show on the field.
 */
final class FirewallRuleSyntax
{
    /** The names in Debian's `/etc/protocols`, where Proxmox looks them up, and the one it adds. */
    private const PROTOCOLS = [
        'ip', 'hopopt', 'icmp', 'igmp', 'ggp', 'ipencap', 'st', 'tcp', 'egp', 'igp', 'pup', 'udp', 'hmp', 'xns-idp',
        'rdp', 'iso-tp4', 'dccp', 'xtp', 'ddp', 'idpr-cmtp', 'ipv6', 'ipv6-route', 'ipv6-frag', 'idrp', 'rsvp', 'gre',
        'esp', 'ah', 'skip', 'ipv6-icmp', 'ipv6-nonxt', 'ipv6-opts', 'rspf', 'vmtp', 'eigrp', 'ospf', 'ax.25', 'ipip',
        'etherip', 'encap', 'pim', 'ipcomp', 'vrrp', 'l2tp', 'isis', 'sctp', 'fc', 'mobility-header', 'udplite',
        'mpls-in-ip', 'manet', 'hip', 'shim6', 'wesp', 'rohc', 'ethernet', 'icmpv6',
    ];

    /** What Proxmox passes to iptables in one rule. A range counts as two. */
    private const MAX_PORTS = 15;

    /**
     * A rule's fields the way Proxmox writes them: lists without spaces, port
     * ranges with a colon, and the protocol in lowercase.
     *
     * @param  array<string, mixed>  $rule  as the API names its fields
     * @return array<string, mixed>
     */
    public static function normalize(array $rule): array
    {
        foreach (['source_address', 'destination_address', 'source_port', 'destination_port'] as $field) {
            if (is_string($rule[$field] ?? null)) {
                $rule[$field] = implode(',', array_filter(
                    array_map(trim(...), explode(',', $rule[$field])),
                    fn (string $item): bool => $item !== '',
                ));
            }
        }

        foreach (['source_port', 'destination_port'] as $field) {
            if (is_string($rule[$field] ?? null)) {
                $rule[$field] = preg_replace('/(?<=^|,)(\d+)\s*[-:]\s*(\d+)(?=,|$)/', '$1:$2', $rule[$field]);
            }
        }

        if (is_string($rule['protocol'] ?? null)) {
            $rule['protocol'] = strtolower(trim($rule['protocol']));
        }

        return $rule;
    }

    /**
     * What Proxmox would refuse in a normalized rule, by field.
     *
     * @param  array<string, mixed>  $rule  as the API names its fields
     * @return array<string, string>
     */
    public static function problems(array $rule): array
    {
        $value = fn (string $field) => is_string($rule[$field] ?? null) ? $rule[$field] : '';

        return array_filter([
            'protocol' => self::protocolProblem($value('protocol'), hasPorts: $value('source_port').$value('destination_port') !== '' && ! filled($rule['macro'] ?? null)),
            'source_port' => self::portsProblem($value('source_port')),
            'destination_port' => self::portsProblem($value('destination_port')),
            'source_address' => self::addressProblem($value('source_address')),
            'destination_address' => self::addressProblem($value('destination_address')),
        ]);
    }

    private static function protocolProblem(string $protocol, bool $hasPorts): ?string
    {
        if ($protocol === '') {
            return $hasPorts ? __('A port needs a protocol, such as TCP or UDP.') : null;
        }

        $known = ctype_digit($protocol) ? (int) $protocol <= 255 : in_array($protocol, self::PROTOCOLS, true);

        return $known ? null : __("Proxmox doesn't know this protocol. Enter a name such as tcp, or its number.");
    }

    private static function portsProblem(string $ports): ?string
    {
        if ($ports === '') {
            return null;
        }

        $count = 0;

        foreach (explode(',', $ports) as $item) {
            $count += str_contains($item, ':') ? 2 : 1;
            $valid = match (true) {
                preg_match('/^\d+$/', $item) === 1 => (int) $item <= 65535,
                preg_match('/^(\d+):(\d+)$/', $item, $range) === 1 => (int) $range[1] <= (int) $range[2] && (int) $range[2] <= 65535,
                // A service name from `/etc/services`, such as smtp.
                default => preg_match('/^[a-z][a-z0-9+._-]*$/i', $item) === 1,
            };

            if (! $valid) {
                return __('Enter ports or ranges separated by commas, such as 80,443 or 8000:8100.');
            }
        }

        return $count > self::MAX_PORTS ? __('Use at most 15 ports in a rule. A range counts as two.') : null;
    }

    private static function addressProblem(string $addresses): ?string
    {
        // An alias, or an IP set after a plus sign, which are defined in Proxmox.
        if ($addresses === '' || preg_match('#^\+?(dc/|guest/|sdn/)?[a-z][a-z0-9_-]+$#i', $addresses) === 1) {
            return null;
        }

        $versions = [];

        foreach (explode(',', $addresses) as $item) {
            if (($network = self::networkFor($item)) !== null) {
                return __(':address is incomplete. Enter :network for the whole network.', ['address' => $item, 'network' => $network]);
            }

            $version = self::versionOf($item);

            if ($version === null) {
                return __('Enter an IP address, a network such as 203.0.113.0/24 or a range such as 203.0.113.5-203.0.113.20.');
            }

            $versions[$version] = true;
        }

        return count($versions) > 1 ? __('Use IPv4 or IPv6 addresses in one rule, not both.') : null;
    }

    /** The network someone means who types the start of an IPv4 address, such as 203.0.113. */
    private static function networkFor(string $item): ?string
    {
        if (preg_match('/^\d{1,3}(\.\d{1,3}){0,2}\.?$/', $item) !== 1) {
            return null;
        }

        $parts = explode('.', rtrim($item, '.'));

        if (max(array_map(intval(...), $parts)) > 255) {
            return null;
        }

        return implode('.', array_pad($parts, 4, '0')).'/'.(8 * count($parts));
    }

    private static function versionOf(string $item): ?int
    {
        $version = fn (string $address): ?int => match (true) {
            filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false => 4,
            filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false => 6,
            default => null,
        };

        if (str_contains($item, '-')) {
            [$from, $to] = array_map(trim(...), explode('-', $item, 2));

            return $version($from) === $version($to) && $version($from) !== null && strcmp((string) inet_pton($from), (string) inet_pton($to)) <= 0
                ? $version($from)
                : null;
        }

        [$address, $prefix] = [...explode('/', $item, 2), null];
        $found = $version($address);

        if ($prefix !== null && (! ctype_digit($prefix) || (int) $prefix > ($found === 6 ? 128 : 32))) {
            return null;
        }

        return $found;
    }
}
