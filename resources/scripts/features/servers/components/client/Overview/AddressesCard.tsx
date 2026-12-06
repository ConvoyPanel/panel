import type { Address } from '@/types/address.ts'
import { AddressVersion } from '@/types/address.ts'

import {
    Card,
    CardContent,
    CardHeader,
    CardRow,
    CardTitle,
} from '@/components/ui/Card'
import { CopyButton } from '@/components/ui/CopyValue.tsx'
import Skeleton from '@/components/ui/Skeleton.tsx'

interface AddressRow {
    ip: string
    kind: string
}

/**
 * Each address with what it is, then the gateways. The API does not mark a
 * primary address, so "Primary" is only said when there is one IPv4 address
 * and it cannot be anything else.
 */
export const addressRows = (addresses: Address[]): AddressRow[] => {
    const ipv4 = addresses.filter(a => a.version === AddressVersion.IPv4)
    const ipv6 = addresses.filter(a => a.version === AddressVersion.IPv6)
    const gateways = [
        ...new Set(addresses.map(a => a.gateway).filter(Boolean)),
    ] as string[]

    return [
        ...ipv4.map(a => ({
            ip: a.ip,
            kind: ipv4.length === 1 ? 'Primary' : 'IPv4',
        })),
        ...ipv6.map(a => ({ ip: a.ip, kind: 'IPv6' })),
        ...gateways.map(ip => ({ ip, kind: 'Gateway' })),
    ]
}

interface Props {
    addresses: Address[] | undefined
}

/**
 * The server's addresses as 44px rows: the address in ink, what it is muted
 * on the right, and a copy button with an equal 8px inset (Main board).
 */
const AddressesCard = ({ addresses }: Props) => {
    const rows = addresses ? addressRows(addresses) : undefined

    return (
        <Card>
            <CardHeader>
                <CardTitle>Addresses</CardTitle>
            </CardHeader>
            <CardContent variant={'rows'}>
                {rows === undefined ? (
                    [0, 1].map(index => (
                        <CardRow key={index}>
                            <Skeleton className={'h-4 w-32'} />
                        </CardRow>
                    ))
                ) : rows.length === 0 ? (
                    <CardRow className={'text-muted-foreground'}>
                        No addresses
                    </CardRow>
                ) : (
                    rows.map(row => (
                        <CardRow
                            key={`${row.kind}:${row.ip}`}
                            className={'gap-1 pr-2'}
                        >
                            <span
                                className={
                                    'text-foreground min-w-0 flex-1 truncate font-medium tabular-nums'
                                }
                            >
                                {row.ip}
                            </span>
                            <span className={'text-muted-foreground'}>
                                {row.kind}
                            </span>
                            {/* -my-1: the 28px button and the row's 8px
                                padding would make a divided row 45px. */}
                            <CopyButton
                                value={row.ip}
                                label={`${row.kind.toLowerCase()} address`}
                                tone={'ghost'}
                                className={'-my-1'}
                            />
                        </CardRow>
                    ))
                )}
            </CardContent>
        </Card>
    )
}

export default AddressesCard
