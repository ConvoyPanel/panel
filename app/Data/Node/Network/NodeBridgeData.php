<?php

namespace App\Data\Node\Network;

use App\Enums\Node\Network\BridgeKind;
use Illuminate\Support\Arr;
use Spatie\LaravelData\Data;

/**
 * A bridge as the node's own network configuration reports it.
 */
class NodeBridgeData extends Data
{
    public function __construct(
        public string $name,
        public BridgeKind $kind,
        public bool $isVlanAware,
        public bool $isActive,
        public ?string $cidr,
        public ?string $cidr6,
        public ?string $gateway,
        public ?string $comment,
    ) {}

    public static function fromRaw(array $raw): ?self
    {
        $kind = BridgeKind::fromProxmox(Arr::get($raw, 'type'));

        if ($kind === null || ! is_string(Arr::get($raw, 'iface'))) {
            return null;
        }

        $comment = trim((string) Arr::get($raw, 'comments', ''));

        return new self(
            name: $raw['iface'],
            kind: $kind,
            isVlanAware: (bool) Arr::get($raw, 'bridge_vlan_aware', false),
            // SDN vnets have no `active` flag of their own; they exist once applied.
            isActive: (bool) Arr::get($raw, 'active', $kind === BridgeKind::SDN),
            cidr: Arr::get($raw, 'cidr'),
            cidr6: Arr::get($raw, 'cidr6'),
            gateway: Arr::get($raw, 'gateway'),
            comment: $comment === '' ? null : $comment,
        );
    }
}
