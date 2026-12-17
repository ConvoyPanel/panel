<?php

namespace App\Services\Addresses;

use App\Enums\Network\AddressVersion;
use App\Models\NetworkInterface;

class AddressAvailabilityService
{
    /** @param  ?int  $vlanTag  The server's own tag; the bridge's default stands in for none. */
    public function hasSufficientAddresses(int $networkInterfaceId, int $requestedIpv4, int $requestedIpv6, ?int $vlanTag = null): bool
    {
        $networkInterface = NetworkInterface::findOrFail($networkInterfaceId);
        $groups = $networkInterface->poolsServing($vlanTag)->with([
            'addressBlocks' => fn ($query) => $query->withCount(['addresses' => fn ($q) => $q->whereNotNull('server_id')]),
        ])->get();

        $availableIpv4 = gmp_init(0);
        $availableIpv6 = gmp_init(0);

        foreach ($groups as $group) {
            foreach ($group->addressBlocks as $block) {
                $isV4 = $block->version === AddressVersion::IPv4;
                $totalAddressSpace = gmp_pow(2, ($isV4 ? 32 : 128) - $block->prefix_length_from);

                $allocatedCount = gmp_init($block->addresses_count);
                $sizeOfSingleAllocation = gmp_pow(2, ($isV4 ? 32 : 128) - $block->prefix_length_to);
                $allocatedAddressSpace = gmp_mul($allocatedCount, $sizeOfSingleAllocation);

                $available = gmp_sub($totalAddressSpace, $allocatedAddressSpace);

                if ($isV4) {
                    $availableIpv4 = gmp_add($availableIpv4, $available);
                } else {
                    $availableIpv6 = gmp_add($availableIpv6, $available);
                }

                if (gmp_cmp($availableIpv4, $requestedIpv4) >= 0 && gmp_cmp($availableIpv6, $requestedIpv6) >= 0) {
                    return true;
                }
            }
        }

        return gmp_cmp($availableIpv4, $requestedIpv4) >= 0 && gmp_cmp($availableIpv6, $requestedIpv6) >= 0;
    }
}
