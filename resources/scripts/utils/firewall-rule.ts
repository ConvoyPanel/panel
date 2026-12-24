import { t } from '@lingui/core/macro'
import { z } from 'zod'

/** "25, 465" as Proxmox takes it: no spaces around the commas. */
export const tidyList = (value: string): string =>
    value
        .split(',')
        .map(item => item.trim())
        .filter(item => item !== '')
        .join(',')

const isAddress = (value: string, version?: 4 | 6): boolean =>
    (version !== 6 && z.ipv4().safeParse(value).success) ||
    (version !== 4 && z.ipv6().safeParse(value).success)

/** The network someone means who types the start of an IPv4 address. */
const networkFor = (value: string): string | null => {
    if (!/^\d{1,3}(\.\d{1,3}){0,2}\.?$/.test(value)) return null

    const parts = value.replace(/\.$/, '').split('.')
    if (parts.some(part => Number(part) > 255)) return null

    const padded = [...parts, '0', '0', '0'].slice(0, 4).join('.')

    return `${padded}/${8 * parts.length}`
}

const isNetwork = (item: string): boolean => {
    const [address = '', prefix, ...rest] = item.split('/')
    if (rest.length > 0) return false
    if (prefix === undefined) return isAddress(address)
    if (!/^\d{1,3}$/.test(prefix)) return false

    return isAddress(address, 4)
        ? Number(prefix) <= 32
        : isAddress(address, 6) && Number(prefix) <= 128
}

const isRange = (item: string): boolean => {
    const [from = '', to = '', ...rest] = item.split('-').map(s => s.trim())

    return (
        rest.length === 0 &&
        ((isAddress(from, 4) && isAddress(to, 4)) ||
            (isAddress(from, 6) && isAddress(to, 6)))
    )
}

/**
 * What is wrong with the addresses of a firewall rule, or null. A name is an
 * alias or an IP set defined in Proxmox, which only it can check.
 */
export const addressProblem = (value: string): string | null => {
    const addresses = tidyList(value)

    if (
        addresses === '' ||
        /^\+?((dc|guest|sdn)\/)?[a-z][a-z0-9_-]+$/i.test(addresses)
    ) {
        return null
    }

    for (const address of addresses.split(',')) {
        const network = networkFor(address)

        if (network) {
            return t`${address} is incomplete. Enter ${network} for the whole network.`
        }

        if (!isNetwork(address) && !isRange(address)) {
            return t`Enter an IP address, a network such as 203.0.113.0/24 or a range such as 203.0.113.5-203.0.113.20.`
        }
    }

    return null
}
