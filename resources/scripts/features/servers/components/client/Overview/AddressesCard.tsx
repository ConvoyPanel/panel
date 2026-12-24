import { WasLine } from '@/features/servers/components/Was.tsx'
import ExtraAddressesDialog from '@/features/servers/networking/components/ExtraAddressesDialog.tsx'
import { extraAddresses } from '@/features/servers/networking/extra-addresses.ts'
import type { Address } from '@/types/address.ts'
import type { MessageDescriptor } from '@lingui/core'
import { msg } from '@lingui/core/macro'
import { Trans, useLingui } from '@lingui/react/macro'

import {
    Card,
    CardContent,
    CardFooter,
    CardHeader,
    CardRow,
    CardTitle,
} from '@/components/ui/Card'
import { CopyButton } from '@/components/ui/CopyValue.tsx'
import Skeleton from '@/components/ui/Skeleton.tsx'

type AddressKind = 'primary' | 'extra' | 'gateway'

interface AddressRow {
    ip: string
    kind: AddressKind
}

const kindLabels: Record<AddressKind, MessageDescriptor> = {
    primary: msg`Primary`,
    extra: msg`Set up in the OS`,
    gateway: msg`Gateway`,
}

/** What the copy button says it copies. */
const copyLabels: Record<AddressKind, MessageDescriptor> = {
    primary: msg`primary address`,
    extra: msg`address`,
    gateway: msg`gateway address`,
}

/** The primary addresses, the others, then the gateways. */
export const addressRows = (addresses: Address[]): AddressRow[] => {
    const gateways = [
        ...new Set(addresses.map(a => a.gateway).filter(Boolean)),
    ] as string[]

    return [
        ...addresses
            .filter(address => address.isPrimary)
            .map(({ ip }): AddressRow => ({ ip, kind: 'primary' })),
        ...extraAddresses(addresses).map(
            ({ ip }): AddressRow => ({ ip, kind: 'extra' })
        ),
        ...gateways.map((ip): AddressRow => ({ ip, kind: 'gateway' })),
    ]
}

interface Props {
    addresses: Address[] | undefined
    /** What a move changed. The old address goes under the new one. */
    replaced?: App.Data.Server.Migration.AddressChangeData[]
}

/**
 * The server's addresses as 44px rows: the address in ink, what it is muted
 * on the right, and a copy button with an equal 8px inset (Main board).
 */
const AddressesCard = ({ addresses, replaced = [] }: Props) => {
    const { i18n } = useLingui()
    const rows = addresses ? addressRows(addresses) : undefined
    const extra = extraAddresses(addresses ?? [])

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
                            <span className={'flex min-w-0 flex-1 flex-col'}>
                                <span
                                    className={
                                        'text-foreground truncate font-medium tabular-nums'
                                    }
                                >
                                    {row.ip}
                                </span>
                                {row.kind !== 'gateway' &&
                                    replaced
                                        .filter(({ to }) => to === row.ip)
                                        .map(({ from }) => (
                                            <WasLine key={from}>{from}</WasLine>
                                        ))}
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
            {extra.length > 0 && (
                <CardFooter>
                    <ExtraAddressesDialog addresses={extra} />
                </CardFooter>
            )}
        </Card>
    )
}

export default AddressesCard
