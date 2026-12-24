import { AddressBlock } from '@/types/address-block.ts'
import { t } from '@lingui/core/macro'

type Geometry = Pick<
    AddressBlock,
    'baseIp' | 'prefixLengthFrom' | 'prefixLengthTo'
>

const isIpv6 = (ip: string) => ip.includes(':')

/** An IPv6 address's eight groups, with `::` written out. */
const groupsOf = (ip: string) => {
    const [head = '', tail = ''] = ip.split('::')
    const left = head ? head.split(':') : []
    const right = tail ? tail.split(':') : []

    return ip.includes('::')
        ? [
              ...left,
              ...Array<string>(8 - left.length - right.length).fill('0'),
              ...right,
          ]
        : left
}

/** An address as a number, to sort by. BigInt, because an IPv6 address doesn't fit in a number. */
export const addressNumber = (ip: string): bigint =>
    isIpv6(ip)
        ? groupsOf(ip).reduce(
              (total, group) => (total << 16n) + BigInt(`0x${group}`),
              0n
          )
        : ip
              .split('.')
              .reduce((total, octet) => (total << 8n) + BigInt(octet), 0n)

/** How far apart two neighboring addresses in a block are: 1, or the size of the subnet it hands out. */
export const addressStride = (block: Geometry): bigint =>
    1n << BigInt((isIpv6(block.baseIp) ? 128 : 32) - block.prefixLengthTo)

/**
 * The part of an address that differs within its block: `::20` in a /64, `…:20::` where a /48
 * hands out /64s, `.32` in a /24. The heading already shows the rest.
 */
export const shortAddress = (block: Geometry, ip: string): string => {
    if (!isIpv6(ip)) {
        const fixed = Math.min(Math.floor(block.prefixLengthFrom / 8), 3)

        return fixed === 0 ? ip : `.${ip.split('.').slice(fixed).join('.')}`
    }

    const fixed = Math.min(Math.floor(block.prefixLengthFrom / 16), 7)
    const groups = groupsOf(ip).slice(
        fixed,
        Math.max(Math.ceil(block.prefixLengthTo / 16), fixed + 1)
    )

    if (block.prefixLengthTo <= 112) return `…:${groups.join(':')}::`

    const first = groups.findIndex(group => group !== '0')

    return `::${groups.slice(first === -1 ? groups.length - 1 : first).join(':')}`
}

/** Whether an address is in the block's range. */
export const blockContains = (
    block: Pick<Geometry, 'baseIp' | 'prefixLengthFrom'>,
    ip: string
): boolean => {
    if (isIpv6(ip) !== isIpv6(block.baseIp)) return false

    const hostBits = BigInt((isIpv6(ip) ? 128 : 32) - block.prefixLengthFrom)

    return (
        addressNumber(ip) >> hostBits ===
        addressNumber(block.baseIp) >> hostBits
    )
}

/** Which of the addresses the panel holds back this one is. */
export const systemAddressLabel = (
    block: Geometry & Pick<AddressBlock, 'gateway'>,
    ip: string
): string => {
    // A block that hands out subnets only holds back the gateway's.
    if (ip === block.gateway || addressStride(block) !== 1n) return t`Gateway`

    return addressNumber(ip) === addressNumber(block.baseIp)
        ? t`Network`
        : t`Broadcast`
}

/** An address as it's written in full: with its prefix when the block hands out subnets. */
export const fullAddress = (block: Geometry, ip: string): string =>
    addressStride(block) === 1n ? ip : `${ip}/${block.prefixLengthTo}`
