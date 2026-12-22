import { Address, AddressVersion } from '@/types/address.ts'
import { plural, t } from '@lingui/core/macro'

export const versionLabels: Record<AddressVersion, string> = {
    [AddressVersion.IPv4]: 'IPv4',
    [AddressVersion.IPv6]: 'IPv6',
}

/** What a list of addresses is, in one line: how many, and of which versions. */
export const summarizeAddresses = (addresses: Address[]): string => {
    const ipv4 = addresses.filter(a => a.version === AddressVersion.IPv4).length
    const ipv6 = addresses.length - ipv4
    const count = addresses.length

    if (ipv4 > 0 && ipv6 > 0) {
        return t`${plural(count, { one: '# address', other: '# addresses' })} · ${ipv4} IPv4 · ${ipv6} IPv6`
    }

    const version = versionLabels[addresses[0].version]

    return plural(count, {
        one: `# ${version} address`,
        other: `# ${version} addresses`,
    })
}

export type VersionFilter = AddressVersion | 'all'

/** How many of each version a collection holds. */
export const countVersions = (addresses: Address[]) => {
    const ipv4 = addresses.filter(a => a.version === AddressVersion.IPv4).length

    return { ipv4, ipv6: addresses.length - ipv4 }
}
