import {
    FREE_ADDRESSES_PER_PAGE,
    getFreeAddresses,
    resolveAddress,
} from '@/features/servers/addresses/api.ts'
import { versionLabels } from '@/features/servers/networking/address-labels.ts'
import type { Address } from '@/types/address.ts'
import { cn } from '@/utils'
import { t } from '@lingui/core/macro'
import { Plural, Trans } from '@lingui/react/macro'
import { useDebouncedValue } from '@mantine/hooks'
import { IconCornerDownLeft, IconPlus, IconSearch } from '@tabler/icons-react'
import { useInfiniteQuery, useMutation } from '@tanstack/react-query'
import { AxiosError } from 'axios'
import { type ReactNode, forwardRef, useState } from 'react'

import { Button } from '@/components/ui/Button'
import { Checkbox } from '@/components/ui/Checkbox'
import {
    fieldFocusWithin,
    fieldInvalidWithin,
    fieldSurface,
    fieldTransition,
} from '@/components/ui/Field/field-styles.ts'
import Skeleton from '@/components/ui/Skeleton.tsx'
import Spinner from '@/components/ui/Spinner.tsx'

interface Props {
    'nodeId': number | null
    /** Null lists the free addresses on every bridge of the node. */
    'networkInterfaceId': number | null
    /** The server's own VLAN tag on the bridge: only pools serving it are listed. */
    'vlanTag'?: number | null
    'value': Address[]
    'onChange': (addresses: Address[]) => void
    /** Why there is nothing to list yet, such as no network interface picked. */
    'unavailable'?: string
    'aria-invalid'?: boolean
    /** Classes for the scrolling list, such as a lower height cap in a dialog. */
    'listClassName'?: string
}

/** A whole IPv4 or IPv6 address, as opposed to part of one to search for. */
const isWholeAddress = (text: string) =>
    /^\d{1,3}(\.\d{1,3}){3}$/.test(text) ||
    (/^[0-9a-f:.]+$/i.test(text) && text.split(':').length > 2)

const rejection = (error: unknown): string =>
    (error instanceof AxiosError &&
        (error.response?.data?.errors?.ip?.[0] ??
            error.response?.data?.errors?.network_interface_id?.[0])) ||
    t`Couldn’t add that address.`

const Message = ({ children }: { children: ReactNode }) => (
    <div
        className={
            'text-muted-foreground flex min-h-28 flex-col items-center justify-center gap-2 px-4 text-center text-sm'
        }
    >
        {children}
    </div>
)

/**
 * Free addresses to give a server, ticked in a list: a search over the
 * addresses in the pools on its bridge, and the ones already ticked at the
 * top while nothing is searched for.
 */
const AddressChecklist = forwardRef<HTMLInputElement, Props>(
    (
        {
            nodeId,
            networkInterfaceId,
            vlanTag = null,
            value,
            onChange,
            unavailable,
            'aria-invalid': invalid,
            listClassName,
        },
        ref
    ) => {
        const [query, setQuery] = useState('')
        const [debouncedQuery] = useDebouncedValue(query.trim(), 250)

        const {
            data,
            fetchNextPage,
            hasNextPage,
            isFetchingNextPage,
            isLoading,
            isError,
            refetch,
        } = useInfiniteQuery({
            queryKey: [
                'admin',
                'nodes',
                nodeId,
                'addresses',
                'free',
                networkInterfaceId,
                vlanTag,
                debouncedQuery,
            ],
            queryFn: ({ pageParam }) =>
                getFreeAddresses({
                    nodeId: nodeId!,
                    networkInterfaceId,
                    vlanTag,
                    query: debouncedQuery,
                    page: pageParam,
                }),
            initialPageParam: 1,
            getNextPageParam: (last, pages) =>
                last.length < FREE_ADDRESSES_PER_PAGE
                    ? undefined
                    : pages.length + 1,
            enabled: !unavailable && nodeId !== null,
        })

        const selected = value.length
        const picked = new Set(value.map(address => address.id))

        // A whole address can be added by typing it: in a large IPv4 pool or
        // an IPv6 one it usually isn't stored yet, so no search finds it.
        const typed = isWholeAddress(query.trim()) ? query.trim() : null
        const [typedError, setTypedError] = useState<string | null>(null)
        const resolve = useMutation({
            mutationFn: (ip: string) =>
                resolveAddress({
                    nodeId: nodeId!,
                    networkInterfaceId,
                    vlanTag,
                    ip,
                }),
            onSuccess: address => {
                if (!picked.has(address.id)) onChange([...value, address])
                setQuery('')
            },
            onError: error => setTypedError(rejection(error)),
        })
        const addTyped = () => {
            if (!typed || resolve.isPending || nodeId === null) return
            setTypedError(null)
            resolve.mutate(typed)
        }

        // A node can reach a pool through more than one bridge, and then
        // lists its addresses once for each. Ticked ones are listed first
        // while nothing is searched for, so they stay in view.
        const seen = new Set<number>(debouncedQuery ? [] : picked)
        const rows = [
            ...(debouncedQuery ? [] : value),
            ...(data?.pages.flat() ?? []).filter(address => {
                if (seen.has(address.id)) return false
                seen.add(address.id)
                return true
            }),
        ]

        const toggle = (address: Address, checked: boolean) =>
            onChange(
                checked
                    ? [...value, address]
                    : value.filter(other => other.id !== address.id)
            )

        const isMixed = new Set(rows.map(address => address.version)).size > 1

        // Offered unless the list already shows exactly that address.
        const offerTyped =
            typed !== null &&
            !rows.some(address => address.ip === typed.toLowerCase())

        const addRow = offerTyped && (
            <li>
                <button
                    type={'button'}
                    onClick={addTyped}
                    disabled={resolve.isPending}
                    className={
                        'rounded-control hover:bg-hover focus-visible:bg-hover flex h-9 w-full cursor-default items-center gap-3 px-2.5 text-left outline-none'
                    }
                >
                    {resolve.isPending ? (
                        <Spinner className={'size-4'} />
                    ) : (
                        <IconPlus aria-hidden className={'text-faint size-4'} />
                    )}
                    <span className={'min-w-0 flex-1 truncate text-sm'}>
                        <Trans>
                            Add{' '}
                            <span
                                className={'text-foreground font-mono text-xs'}
                            >
                                {typed}
                            </span>
                        </Trans>
                    </span>
                    <IconCornerDownLeft
                        aria-hidden
                        className={'text-faint hidden size-3.5 sm:block'}
                    />
                </button>
            </li>
        )

        return (
            <div
                className={cn(
                    fieldSurface,
                    fieldTransition,
                    !unavailable && fieldFocusWithin,
                    fieldInvalidWithin,
                    'overflow-hidden'
                )}
            >
                {/* Nothing to search until there is a list. */}
                <div
                    hidden={!!unavailable}
                    className={
                        'flex h-10 items-center gap-2 border-b pr-2 pl-3'
                    }
                >
                    <IconSearch
                        aria-hidden
                        className={'text-faint size-4 shrink-0'}
                    />
                    <input
                        ref={ref}
                        value={query}
                        onChange={event => {
                            setQuery(event.target.value)
                            setTypedError(null)
                        }}
                        onKeyDown={event => {
                            // Never the form's submit: Enter here adds the
                            // address that was typed, if it's a whole one.
                            if (event.key !== 'Enter') return
                            event.preventDefault()
                            const exact = rows.find(
                                address => address.ip === typed?.toLowerCase()
                            )
                            if (exact) {
                                if (!picked.has(exact.id)) toggle(exact, true)
                                setQuery('')
                            } else {
                                addTyped()
                            }
                        }}
                        aria-invalid={invalid || undefined}
                        placeholder={t`Search, or type an address to add`}
                        aria-label={t`Search free addresses`}
                        className={
                            'placeholder:text-faint min-w-0 flex-1 bg-transparent text-base outline-none sm:text-sm'
                        }
                    />
                    {value.length > 0 && (
                        <span
                            className={
                                'text-muted-foreground flex shrink-0 items-center gap-1 text-xs tabular-nums'
                            }
                        >
                            <Plural
                                value={selected}
                                one={'# selected'}
                                other={'# selected'}
                            />
                            <Button
                                type={'button'}
                                variant={'ghost'}
                                size={'sm'}
                                onClick={() => onChange([])}
                            >
                                <Trans>Clear</Trans>
                            </Button>
                        </span>
                    )}
                </div>

                {typedError && (
                    <p
                        role={'alert'}
                        className={
                            'text-destructive border-b px-3 py-2 text-sm'
                        }
                    >
                        {typedError}
                    </p>
                )}

                {unavailable ? (
                    <Message>{unavailable}</Message>
                ) : isError && !data ? (
                    <Message>
                        <Trans>Couldn’t load the addresses.</Trans>
                        <Button
                            type={'button'}
                            variant={'outline'}
                            size={'sm'}
                            onClick={() => void refetch()}
                        >
                            <Trans>Try again</Trans>
                        </Button>
                    </Message>
                ) : isLoading && rows.length === 0 ? (
                    <div className={'space-y-1 p-1'}>
                        {[0, 1, 2, 3].map(row => (
                            <Skeleton key={row} className={'h-9 w-full'} />
                        ))}
                    </div>
                ) : rows.length === 0 && offerTyped ? (
                    <ul aria-label={t`Free addresses`} className={'p-1'}>
                        {addRow}
                    </ul>
                ) : rows.length === 0 ? (
                    <Message>
                        {debouncedQuery
                            ? t`No free addresses match “${debouncedQuery}”.`
                            : networkInterfaceId
                              ? t`No free addresses in the pools on this network interface.`
                              : t`No free addresses in the pools on this node.`}
                    </Message>
                ) : (
                    <ul
                        aria-label={t`Free addresses`}
                        // Relative: each checkbox has a hidden input placed
                        // absolutely, and with no positioned ancestor below
                        // the dialog they lengthen the dialog, not the list.
                        className={cn(
                            'relative max-h-64 overflow-y-auto p-1',
                            listClassName
                        )}
                        onScroll={event => {
                            const list = event.currentTarget
                            if (
                                hasNextPage &&
                                !isFetchingNextPage &&
                                list.scrollTop + list.clientHeight >=
                                    list.scrollHeight - 48
                            ) {
                                void fetchNextPage()
                            }
                        }}
                    >
                        {addRow}
                        {rows.map(address => {
                            const checked = picked.has(address.id)

                            return (
                                <li key={address.id}>
                                    <label
                                        className={
                                            'rounded-control hover:bg-hover flex h-9 cursor-default items-center gap-3 px-2.5'
                                        }
                                    >
                                        <Checkbox
                                            checked={checked}
                                            onCheckedChange={next =>
                                                toggle(address, next === true)
                                            }
                                        />
                                        <span
                                            className={
                                                'text-foreground min-w-0 flex-1 truncate font-mono text-xs'
                                            }
                                        >
                                            {address.ip}
                                            <span className={'text-faint'}>
                                                /{address.prefixLength}
                                            </span>
                                        </span>
                                        {isMixed && (
                                            <span
                                                className={
                                                    'text-muted-foreground text-xs'
                                                }
                                            >
                                                {versionLabels[address.version]}
                                            </span>
                                        )}
                                    </label>
                                </li>
                            )
                        })}
                        {isFetchingNextPage && (
                            <li aria-hidden>
                                <Skeleton className={'m-0.5 h-8'} />
                            </li>
                        )}
                    </ul>
                )}
            </div>
        )
    }
)
AddressChecklist.displayName = 'AddressChecklist'

export default AddressChecklist
