import type { ServerNetwork } from '@/features/servers/placement/api.ts'
import { formatNumber } from '@/utils/format.ts'
import { t } from '@lingui/core/macro'

/** The VLAN a server ends up on, or the bridge's name where nothing is tagged. */
export const networkLabel = (network: ServerNetwork) => {
    const tag = network.effectiveVlanTag

    return tag === null ? network.networkInterfaceName : t`VLAN ${tag}`
}

/**
 * Its free addresses of the version the server gets. Null when there are more
 * than anybody could count, as in an IPv6 /64.
 */
export const networkFree = (
    network: ServerNetwork,
    { ipv4Count, ipv6Count }: { ipv4Count: number; ipv6Count: number }
) => {
    const free =
        ipv4Count === 0 && ipv6Count > 0
            ? network.freeIpv6Count
            : network.freeIpv4Count
    if (free === null) return null

    const amount = formatNumber(free)

    return t`${amount} free`
}
