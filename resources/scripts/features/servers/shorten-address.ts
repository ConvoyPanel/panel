/** Longer than an IPv4 address with a port, so only IPv6 and names are cut. */
const MAX_LENGTH = 24

export const isLongAddress = (address: string): boolean =>
    address.length > MAX_LENGTH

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
    if (!isLongAddress(address) || !address.includes(':')) return address

    const groups = groupsOf(address)

    return `${groups.slice(0, 4).join(':')}…${groups.at(-1)}`
}
