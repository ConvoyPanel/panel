import {
    isLongAddress,
    shortenAddress,
} from '@/features/servers/shorten-address.ts'
import type { ConnectAddress } from '@/types/server.ts'
import { cn } from '@/utils'
import { Plural, Trans, useLingui } from '@lingui/react/macro'

import CopyValue, { CopyButton } from '@/components/ui/CopyValue.tsx'
import {
    Popover,
    PopoverContent,
    PopoverTrigger,
} from '@/components/ui/Popover'
import {
    Tooltip,
    TooltipContent,
    TooltipProvider,
    TooltipTrigger,
} from '@/components/ui/Tooltip'

/** What an address is, in the list of all of them. */
const Kind = ({ address }: { address: ConnectAddress }) => {
    const port = address.port ?? 0

    if (address.kind === 'forward') {
        return address.protocol === 'udp' ? (
            <Trans>UDP port {port}</Trans>
        ) : (
            <Trans>Port {port}</Trans>
        )
    }

    if (address.kind === 'private') return <Trans>Private</Trans>

    return address.value.includes(':') ? 'IPv6' : 'IPv4'
}

/** "+2", which opens a list of all of the server's addresses. */
const MoreAddresses = ({ addresses }: { addresses: ConnectAddress[] }) => {
    const { t } = useLingui()
    const more = addresses.length - 1

    return (
        <Popover>
            <PopoverTrigger
                render={
                    <button
                        type={'button'}
                        className={
                            'bg-hover text-muted-foreground hover:text-foreground data-popup-open:text-foreground focus-visible:shadow-focus relative h-5 shrink-0 cursor-pointer rounded-[5px] px-1.5 text-xs font-medium tabular-nums outline-none after:absolute after:-inset-2 pointer-coarse:after:-top-1 pointer-coarse:after:-right-4 pointer-coarse:after:-bottom-4 pointer-coarse:after:-left-1'
                        }
                    >
                        +{more}{' '}
                        <span className={'sr-only'}>
                            <Plural
                                value={more}
                                one={'more address'}
                                other={'more addresses'}
                            />
                        </span>
                    </button>
                }
            />
            <PopoverContent
                align={'start'}
                aria-label={t`Addresses`}
                className={
                    'max-h-[min(20rem,var(--available-height))] w-max max-w-[min(26rem,calc(100vw-1.5rem))] gap-0 overflow-y-auto p-1'
                }
            >
                <ul>
                    {addresses.map(address => (
                        <li
                            key={`${address.value} ${address.protocol} ${address.port}`}
                            className={'flex min-h-8 items-center pl-2.5'}
                        >
                            <span
                                className={
                                    'text-foreground min-w-0 flex-1 [overflow-wrap:anywhere] tabular-nums'
                                }
                            >
                                {address.value}
                            </span>
                            <span
                                className={
                                    'text-muted-foreground text-hint shrink-0 pr-1 pl-5'
                                }
                            >
                                <Kind address={address} />
                            </span>
                            <CopyButton
                                value={address.value}
                                label={address.value}
                                tone={'ghost'}
                            />
                        </li>
                    ))}
                </ul>
            </PopoverContent>
        </Popover>
    )
}

interface Props {
    /** The one people reach the server at comes first. */
    addresses: ConnectAddress[]
    /** Shorten only when the line is too narrow, for a list without a hover. */
    fit?: boolean
    className?: string
}

/**
 * How a server is reached, on one line whatever it has: its first address and
 * a count that opens the others. Clicking the address copies all of it.
 */
const ServerAddresses = ({ addresses, fit = false, className }: Props) => {
    const { t } = useLingui()
    const first = addresses[0]

    if (!first) {
        return (
            <span className={cn('text-faint', className)}>
                <Trans>None</Trans>
            </span>
        )
    }

    const { value } = first
    // Cut by the browser, with what's after the last colon kept: the port of
    // a forward, or the last group of an IPv6 address on a narrow phone.
    const isCut = fit || (first.kind === 'forward' && isLongAddress(value))
    const short = isCut ? value : shortenAddress(value)
    const tail = value.lastIndexOf(':')

    const address = (
        <CopyValue
            label={t`address`}
            value={value}
            className={cn(
                'text-muted-foreground whitespace-nowrap',
                isCut && tail > 0 && 'flex min-w-0',
                // The server's name is right above it.
                'pointer-coarse:after:-top-1'
            )}
        >
            {isCut && tail > 0 ? (
                <>
                    <span className={'truncate'}>{value.slice(0, tail)}</span>
                    <span>{value.slice(tail)}</span>
                </>
            ) : (
                short
            )}
        </CopyValue>
    )

    return (
        <span className={cn('flex min-w-0 items-center gap-1.5', className)}>
            {fit || !isLongAddress(value) ? (
                address
            ) : (
                <TooltipProvider>
                    <Tooltip>
                        <TooltipTrigger asChild>
                            <span className={'flex max-w-44 min-w-0'}>
                                {address}
                            </span>
                        </TooltipTrigger>
                        <TooltipContent className={'max-w-none tabular-nums'}>
                            {value}
                        </TooltipContent>
                    </Tooltip>
                </TooltipProvider>
            )}
            {addresses.length > 1 && <MoreAddresses addresses={addresses} />}
        </span>
    )
}

export default ServerAddresses
