/** Longer than an IPv4 address with a port. */
const MAX_LENGTH = 24

export const isLongAddress = (address: string): boolean =>
    address.length > MAX_LENGTH

/** Not a name or an IPv4 address with a port. */
const isIpv6 = (address: string): boolean =>
    /^[\da-f:]+$/i.test(address) && address.split(':').length > 2

/** An IPv6 address's eight groups, with the ones `::` stands for as 0. */
const groupsOf = (address: string): string[] => {
    const [start, end] = address
        .split('::')
        .map(part => part.split(':').filter(Boolean))
    if (!end) return start

    return [
        ...start,
        ...Array<string>(Math.max(0, 8 - start.length - end.length)).fill('0'),
        ...end,
    ]
}

/**
 * A long IPv6 address without its middle: the network (the first four groups)
 * and the last group, which tell two servers apart.
 */
export const shortenAddress = (address: string): string => {
    if (!isLongAddress(address) || !isIpv6(address)) return address

    const groups = groupsOf(address)

    return `${groups.slice(0, 4).join(':')}…${groups.at(-1)}`
}
