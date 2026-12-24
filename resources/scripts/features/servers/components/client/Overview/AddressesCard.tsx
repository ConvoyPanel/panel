import type { Address } from '@/types/address.ts'
import { AddressVersion } from '@/types/address.ts'
import type { MessageDescriptor } from '@lingui/core'
import { msg } from '@lingui/core/macro'
import { Trans, useLingui } from '@lingui/react/macro'

import {
    Card,
    CardContent,
    CardHeader,
    CardRow,
    CardTitle,
} from '@/components/ui/Card'
import { CopyButton } from '@/components/ui/CopyValue.tsx'
import Skeleton from '@/components/ui/Skeleton.tsx'

type AddressKind = 'primary' | 'ipv4' | 'ipv6' | 'gateway'

interface AddressRow {
    ip: string
    kind: AddressKind
}

const kindLabels: Record<AddressKind, MessageDescriptor> = {
    primary: msg`Primary`,
    ipv4: msg`IPv4`,
    ipv6: msg`IPv6`,
    gateway: msg`Gateway`,
}

/** What the copy button says it copies. */
const copyLabels: Record<AddressKind, MessageDescriptor> = {
    primary: msg`primary address`,
    ipv4: msg`IPv4 address`,
    ipv6: msg`IPv6 address`,
    gateway: msg`gateway address`,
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
        ...ipv4.map(
            (a): AddressRow => ({
                ip: a.ip,
                kind: ipv4.length === 1 ? 'primary' : 'ipv4',
            })
        ),
        ...ipv6.map((a): AddressRow => ({ ip: a.ip, kind: 'ipv6' })),
        ...gateways.map((ip): AddressRow => ({ ip, kind: 'gateway' })),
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
    const { i18n } = useLingui()
    const rows = addresses ? addressRows(addresses) : undefined

    return (
        <Card>
            <CardHeader>
                <CardTitle>
                    <Trans>Addresses</Trans>
                </CardTitle>
            </CardHeader>
            <CardContent variant={'rows'}>
                {rows === undefined ? (
                    // As many as a server with IPv4, IPv6 and their gateways,
                    // so the rows start at the height they end up with.
                    [0, 1, 2, 3].map(index => (
                        <CardRow key={index}>
                            <Skeleton className={'h-4 w-32'} />
                        </CardRow>
                    ))
                ) : rows.length === 0 ? (
                    <CardRow className={'text-muted-foreground'}>
                        <Trans>No addresses</Trans>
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
                                {i18n._(kindLabels[row.kind])}
                            </span>
                            <CopyButton
                                value={row.ip}
                                label={i18n._(copyLabels[row.kind])}
                                tone={'ghost'}
                            />
                        </CardRow>
                    ))
                )}
            </CardContent>
        </Card>
    )
}

export default AddressesCard
