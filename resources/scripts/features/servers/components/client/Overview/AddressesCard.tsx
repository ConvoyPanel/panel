import { formerly } from '@/features/servers/address-change.ts'
import { Breakable, WasLine } from '@/features/servers/components/Was.tsx'
import ExtraAddressesDialog from '@/features/servers/networking/components/ExtraAddressesDialog.tsx'
import { extraAddresses } from '@/features/servers/networking/extra-addresses.ts'
import {
    type PortForward,
    type PortForwardSettings,
    type PortForwardSource,
    usePortForwards,
} from '@/features/servers/port-forwards/api.ts'
import type { Address } from '@/types/address.ts'
import type { Server } from '@/types/server.ts'
import { isPrivateAddress, withPort } from '@/utils/addresses.ts'
import { isolate } from '@/utils/bidi.ts'
import { t } from '@lingui/core/macro'
import { Plural, Trans } from '@lingui/react/macro'
import { Link } from '@tanstack/react-router'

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

/** More than these are on the Networking page. */
const FORWARDS_SHOWN = 5

interface AddressRow {
    value: string
    /** What it is, on the right. */
    label: string
    /** What the copy button says it copies. */
    copyLabel: string
}

/** The primary addresses, the others, then the gateways. */
const addressRows = (addresses: Address[]): AddressRow[] => {
    const gateways = [
        ...new Set(addresses.map(a => a.gateway).filter(Boolean)),
    ] as string[]

    return [
        ...addresses
            .filter(address => address.isPrimary)
            .map(({ ip }) =>
                isPrivateAddress(ip)
                    ? {
                          value: ip,
                          label: t({
                              message: 'Private',
                              context: 'IP address',
                          }),
                          copyLabel: t`private address`,
                      }
                    : {
                          value: ip,
                          label: t`Primary`,
                          copyLabel: t`primary address`,
                      }
            ),
        ...extraAddresses(addresses).map(({ ip }) => ({
            value: ip,
            label: t`Set up in the OS`,
            copyLabel: t`address`,
        })),
        ...gateways.map(ip => ({
            value: ip,
            label: t`Gateway`,
            copyLabel: t`gateway address`,
        })),
    ]
}

/** With what it was before a move under it, and then on as many lines as it takes. */
const AddressValue = ({ value, former }: { value: string; former?: string }) =>
    former ? (
        <span className={'min-w-0 flex-1'}>
            <span
                className={
                    'text-foreground block font-medium text-balance tabular-nums'
                }
            >
                <Breakable>{value}</Breakable>
            </span>
            <span className={'block'}>
                <WasLine>{former}</WasLine>
            </span>
        </span>
    ) : (
        <span
            className={
                'text-foreground min-w-0 flex-1 truncate font-medium tabular-nums'
            }
        >
            {value}
        </span>
    )

const isSsh = (forward: PortForward) =>
    forward.privatePort === 22 && forward.protocol !== 'udp'

const forwardLabel = (forward: PortForward) => {
    const { description, privatePort } = forward
    if (isSsh(forward)) return 'SSH'

    return description ? isolate(description) : t`Port ${privatePort}`
}

/** The forwards that work, SSH first. */
const workingForwards = (settings: PortForwardSettings | undefined) =>
    settings?.publicAddress
        ? settings.forwards
              .filter(forward => !forward.isRefused)
              .sort((a, b) => Number(isSsh(b)) - Number(isSsh(a)))
        : []

interface Props {
    server: Server | undefined
    addresses: Address[] | undefined
    /** The admin API, for a role that reads servers and doesn't run them. */
    source?: PortForwardSource
}

/**
 * The server's addresses as 44px rows: the address in ink, what it is muted
 * on the right, and a copy button with an equal 8px inset (Main board). Behind
 * NAT the public address and port of each forward come first.
 */
const AddressesCard = ({ server, addresses, source = 'client' }: Props) => {
    const { data: settings, isLoading } = usePortForwards(
        server?.uuid ?? '',
        !!server &&
            (source === 'admin' ||
                server.permissions.includes('firewall.read')),
        source
    )
    const forwards = workingForwards(settings)
    const moreForwards = forwards.length - FORWARDS_SHOWN
    // Both at once, or the forwards push the addresses down.
    const rows =
        server && addresses && !isLoading
            ? [
                  ...forwards.slice(0, FORWARDS_SHOWN).map(forward => ({
                      value: withPort(
                          settings!.publicAddress!,
                          forward.publicPort
                      ),
                      label: forwardLabel(forward),
                      copyLabel: isSsh(forward)
                          ? t`SSH address`
                          : t`public address`,
                  })),
                  ...addressRows(addresses),
              ]
            : undefined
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
                            key={`${row.label}:${row.value}`}
                            className={'gap-1 pr-2'}
                        >
                            <AddressValue
                                value={row.value}
                                former={formerly(server, row.value)}
                            />
                            <span
                                className={
                                    'text-muted-foreground max-w-1/2 truncate'
                                }
                            >
                                {row.label}
                            </span>
                            <CopyButton
                                value={row.value}
                                label={row.copyLabel}
                                tone={'ghost'}
                            />
                        </CardRow>
                    ))
                )}
                {server && rows && moreForwards > 0 && (
                    <CardRow>
                        <Link
                            to={'/servers/$serverUuid/networking'}
                            params={{ serverUuid: server.uuidShort }}
                            className={
                                'text-muted-foreground hover:text-foreground underline-offset-4 hover:underline'
                            }
                        >
                            <Plural
                                value={moreForwards}
                                one={'# more port forward'}
                                other={'# more port forwards'}
                            />
                        </Link>
                    </CardRow>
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
