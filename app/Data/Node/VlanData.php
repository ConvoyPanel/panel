<?php

namespace App\Data\Node;

use App\Models\NetworkInterface;
use App\Models\Vlan;
use Spatie\LaravelData\Attributes\MapInputName;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Mappers\SnakeCaseMapper;

#[MapInputName(SnakeCaseMapper::class)]
class VlanData extends Data
{
    public function __construct(
        /**
         * Null for a VLAN that is in use but was never declared — a server
         * carries the tag, but no `vlans` row describes it. Nothing stops that
         * today (server tags are validated for range and bridge awareness, not
         * against the registry), and hiding those would hide the servers on
         * them. Such a VLAN can't be renamed or deleted until it's declared.
         */
        public ?int $id,
        public int $networkInterfaceId,
        public int $tag,
        public ?string $name,
        public ?string $description,
        public int $serversCount,
        /**
         * Whether the bridge lets this tag through: it's VLAN-aware in
         * Proxmox and the tag is in its allowed list.
         */
        public bool $isAllowed,
    ) {}

    public static function fromModel(Vlan $vlan): self
    {
        return new self(
            id: $vlan->id,
            networkInterfaceId: $vlan->network_interface_id,
            tag: $vlan->tag,
            name: $vlan->name,
            description: $vlan->description,
            serversCount: (int) ($vlan->servers_count ?? 0),
            isAllowed: $vlan->networkInterface->carriesVlan($vlan->tag),
        );
    }

    public static function undeclared(NetworkInterface $interface, int $tag, int $serversCount): self
    {
        return new self(
            id: null,
            networkInterfaceId: $interface->id,
            tag: $tag,
            name: null,
            description: null,
            serversCount: $serversCount,
            isAllowed: $interface->carriesVlan($tag),
        );
    }
}
