<?php

namespace App\Enums\Node\Network;

enum BridgeKind: string
{
    case LINUX = 'linux';
    case OVS = 'ovs';
    case SDN = 'sdn';

    /**
     * Maps PVE's interface `type`. Anything that isn't a bridge a guest can be
     * plugged into maps to null.
     */
    public static function fromProxmox(?string $type): ?self
    {
        return match ($type) {
            'bridge' => self::LINUX,
            'OVSBridge' => self::OVS,
            'vnet' => self::SDN,
            default => null,
        };
    }
}
