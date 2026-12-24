import { addressNumber, blockContains } from '@/features/ipam/addressLabel.ts'
import { AddressVersion } from '@/types/address.ts'
import { isIpAddress } from '@/utils/validation.ts'
import { plural, t } from '@lingui/core/macro'
import { z } from 'zod'

/** Past this many the panel creates a block's addresses when servers need them. */
const MAX_LISTED = 65_536n

/** The choice that gives each server a single address, whichever the IP version. */
export const ONE_ADDRESS = 'one'

const cidr = z.union([z.cidrv4(), z.cidrv6()])

/** A network as it is typed, `203.0.113.0/24`, or null when it isn't one. */
export const parseNetwork = (value: string) => {
    const network = value.trim()
    if (!cidr.safeParse(network).success) return null

    const [baseIp = '', prefix] = network.split('/')

    return {
        baseIp,
        prefixLengthFrom: Number(prefix),
        maxPrefix: baseIp.includes(':') ? 128 : 32,
    }
}

type Network = NonNullable<ReturnType<typeof parseNetwork>>

/** How long the prefix of what each server gets is. */
const unitPrefix = (network: Network, eachServerGets: string) =>
    eachServerGets === ONE_ADDRESS ? network.maxPrefix : Number(eachServerGets)

/** What a network's form asks for: see `NetworkFields`. */
export const networkFields = {
    network: z.string().refine(value => parseNetwork(value) !== null, {
        error: () => t`Enter a network such as 203.0.113.0/24.`,
    }),
    gateway: z.string(),
    /** `ONE_ADDRESS`, or the prefix length of a range. */
    eachServerGets: z.string(),
}

/** The bridge a pool is attached to: see `PoolNodeFields`. */
export const poolNodeFields = {
    nodeId: z.string().min(1, { error: () => t`Required` }),
    networkInterfaceId: z.string().min(1, { error: () => t`Required` }),
    // '' is any VLAN.
    vlanTag: z.string(),
}

type NetworkValues = {
    network: string
    gateway: string
    eachServerGets: string
}

export const checkGateway = (
    { network, gateway }: Pick<NetworkValues, 'network' | 'gateway'>,
    context: z.RefinementCtx
) => {
    const parsed = parseNetwork(network)
    const address = gateway.trim()
    if (address === '') return

    if (!isIpAddress(address)) {
        context.addIssue({
            code: 'custom',
            message: t`Enter an IP address.`,
            path: ['gateway'],
        })
    } else if (parsed && address.includes(':') !== (parsed.maxPrefix === 128)) {
        context.addIssue({
            code: 'custom',
            message: t`The gateway and the network aren’t the same IP version.`,
            path: ['gateway'],
        })
    }
}

/** A network's form values as an address block has them. */
export const toBlockRange = (values: NetworkValues) => {
    const network = parseNetwork(values.network)
    if (!network) throw new Error('The form lets only a network through.')

    return {
        version:
            network.maxPrefix === 128
                ? AddressVersion.IPv6
                : AddressVersion.IPv4,
        baseIp: network.baseIp,
        gateway: values.gateway.trim(),
        prefixLengthFrom: network.prefixLengthFrom,
        prefixLengthTo: unitPrefix(network, values.eachServerGets),
    }
}

/**
 * What each server can get from the network: one address, or a range that
 * fits in it. `current` is what the block hands out already.
 */
export const eachServerOptions = (value: string, current?: string) => {
    const network = parseNetwork(value)
    const isIpv6 = network?.maxPrefix === 128
    const sizes = isIpv6
        ? [112, 96, 80, 64, 60, 56, 48]
        : [30, 29, 28, 27, 26, 25, 24]

    if (
        current &&
        current !== ONE_ADDRESS &&
        !sizes.includes(Number(current))
    ) {
        sizes.push(Number(current))
        sizes.sort((a, b) => b - a)
    }

    return [
        { value: ONE_ADDRESS, label: t`One address` },
        ...sizes
            .filter(
                size =>
                    size >= (network?.prefixLengthFrom ?? 28) &&
                    size < (network?.maxPrefix ?? 32)
            )
            .map(size => ({
                value: String(size),
                label: isIpv6
                    ? t`A /${size} network`
                    : t`${2 ** (32 - size)} addresses (/${size})`,
            })),
    ]
}

/** "256 addresses, 253 usable", or null until a network is entered. */
export const networkSummary = ({
    network: value,
    gateway,
    eachServerGets,
}: NetworkValues) => {
    const network = parseNetwork(value)
    if (!network) return null

    const prefix = unitPrefix(network, eachServerGets)
    if (prefix < network.prefixLengthFrom) return null

    const units = 1n << BigInt(prefix - network.prefixLengthFrom)
    if (units > MAX_LISTED) {
        return t`Addresses are created as servers need them.`
    }

    // What the panel holds back: see AddressBlock::systemReservedAddresses().
    const total = Number(units)
    const host = BigInt(network.maxPrefix - network.prefixLengthFrom)
    const first = (addressNumber(network.baseIp) >> host) << host
    const held = new Set<bigint>()
    const isOneAddress = prefix === network.maxPrefix

    if (isOneAddress && network.maxPrefix === 128) held.add(0n)
    if (isOneAddress && network.maxPrefix === 32 && total > 2) {
        held.add(0n)
        held.add(units - 1n)
    }
    if (isIpAddress(gateway) && blockContains(network, gateway)) {
        held.add(
            (addressNumber(gateway) - first) >>
                BigInt(network.maxPrefix - prefix)
        )
    }

    const usable = total - held.size

    return isOneAddress
        ? t`${plural(total, { one: '# address', other: '# addresses' })}, ${plural(usable, { one: '# usable', other: '# usable' })}`
        : t`${plural(total, { one: '# range', other: '# ranges' })}, ${plural(usable, { one: '# usable', other: '# usable' })}`
}
