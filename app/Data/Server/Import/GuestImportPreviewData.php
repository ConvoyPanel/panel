<?php

namespace App\Data\Server\Import;

use App\Data\Transformers\JsonObjectTransformer;
use App\Enums\Server\ImportBlockReason;
use Spatie\LaravelData\Attributes\WithTransformer;
use Spatie\LaravelData\Data;

/**
 * One guest, read fresh, and everything importing it would record. Nothing is
 * written to produce this.
 */
class GuestImportPreviewData extends Data
{
    public function __construct(
        public readonly int $nodeId,
        public readonly string $nodeName,
        public readonly int $vmid,
        public readonly ?string $name,
        public readonly int $cpuCount,
        /** Bytes. */
        public readonly int $memory,
        /** The config's digest. The import sends it back, and is refused if the guest changed since. */
        public readonly string $digest,
        /** What Convoy recognizes the guest by after the import. */
        public readonly ?string $smbiosUuid,
        /** The server that this guest was the VM of, if that server has none anymore. */
        public readonly ?ImportPreviousServerData $previousServer,
        /** `net0`'s bridge. */
        public readonly ?string $bridge,
        public readonly ?string $macAddress,
        public readonly ?int $vlanTag,
        /** The bridge as a Convoy network interface on this node. Null when Convoy doesn't know it. */
        public readonly ?int $networkInterfaceId,
        public readonly bool $isInterfaceVlanAware,
        /**
         * Proxmox lists the bridge, so whether it is VLAN-aware is set there
         * and not in Convoy. Only read for a tagged guest.
         */
        public readonly bool $isVlanAwareSetInProxmox,
        /**
         * Pools attached to that interface, for adding a block an address falls in.
         *
         * @var array<int, ImportRefData>
         */
        public readonly array $pools,
        /** @var array<int, ImportDiskData> boot disk first */
        public readonly array $disks,
        /** @var array<int, ImportAddressData> from `ipconfig0`, then the others of the previous server */
        public readonly array $addresses,
        /**
         * NICs past `net0` (`net1`, ...). Convoy models one NIC, so these are
         * removed from the guest on import.
         *
         * @var array<int, string>
         */
        public readonly array $extraInterfaces,
        /**
         * The guest has firewall rules, or a policy that drops traffic, that
         * aren't in effect because its firewall is off. Importing turns it on.
         */
        public readonly bool $hasDormantFirewallRules,
        /**
         * The guest's tags in Proxmox that a server can have too, to offer on import.
         *
         * @var list<string>
         */
        public readonly array $tags,
        public readonly ?ImportBlockReason $blockReason,
        /** @var array<string, mixed>|null */
        #[WithTransformer(JsonObjectTransformer::class)]
        public readonly ?array $blockProperties,
    ) {}
}
