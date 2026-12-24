import Can from '@/features/auth/components/Can.tsx'
import useAdminPermission from '@/features/auth/use-admin-permission.ts'
import {
    addressNumber,
    addressStride,
    fullAddress,
    shortAddress,
} from '@/features/ipam/addressLabel.ts'
import { addressCapacity } from '@/features/ipam/capacity.ts'
import AddressBulkActions from '@/features/ipam/components/AddressBlock/AddressBulkActions.tsx'
import AddressMap, {
    STATE_LABELS,
} from '@/features/ipam/components/AddressBlock/AddressMap.tsx'
import AssignAddressModal from '@/features/ipam/components/AddressBlock/AssignAddressModal.tsx'
import GenerateAddressesModal from '@/features/ipam/components/AddressBlock/GenerateAddressesModal.tsx'
import { blockLabel } from '@/features/ipam/components/AddressBlock/blockCidr.ts'
import AddressSpaceSummary from '@/features/ipam/components/AddressSpaceSummary.tsx'
import { AddressBlock } from '@/types/address-block.ts'
import {
    AddressMap as AddressMapPayload,
    AddressMapUnit,
} from '@/types/address-map.ts'
import { PaginatedAddresses } from '@/types/address.ts'
import { Mutator } from '@/types/query.ts'
import { i18n } from '@lingui/core'
import { plural, t } from '@lingui/core/macro'
import { Trans } from '@lingui/react/macro'
import { Fragment, useState } from 'react'

import { Button } from '@/components/ui/Button'
import {
    Card,
    CardAction,
    CardContent,
    CardFooter,
    CardHeader,
    CardTitle,
} from '@/components/ui/Card'
import CollectionErrorState from '@/components/ui/EmptyStates/CollectionErrorState.tsx'
import Skeleton from '@/components/ui/Skeleton.tsx'
import {
    SegmentedControl,
    SegmentedControlItem,
} from '@/components/ui/ToggleGroup'

export type AddressBlockView = 'map' | 'list'

interface Props {
    block: AddressBlock | undefined
    mutate: Mutator<PaginatedAddresses>
    view: AddressBlockView
    onViewChange: (view: AddressBlockView) => void
    map: AddressMapPayload | undefined
    isMapError: boolean
    onRetryMap: () => void
    onMove: (at: string) => void
    onFound: (map: AddressMapPayload) => void
    selection: AddressMapUnit[]
    onSelectionChange: (units: AddressMapUnit[]) => void
    /** Shared with the list's faceted filter — one filter, two renderings. */
    stateFilter: string[]
    onStateFilterChange: (states: string[]) => void
}

/**
 * The facts about a block that never change while it is open, for the
 * identity line under its heading: its name, what it hands out and its
 * gateway.
 */
export const blockFacts = (block: AddressBlock): string[] => {
    const { total } = addressCapacity(block.capacity)
    const { gateway, prefixLengthTo } = block

    return [
        blockLabel(block),
        t`Hands out /${prefixLengthTo}`,
        total === null
            ? t`On demand`
            : plural(total, { one: '# unit', other: '# units' }),
        gateway ? t`Gateway ${gateway}` : '',
    ].filter(Boolean)
}

/** The selection in words: the one address and what holds it, a run by its ends, or a count. */
const SelectionSummary = ({
    block,
    selection,
}: {
    block: AddressBlock
    selection: AddressMapUnit[]
}) => {
    const count = selection.length
    const only = count === 1 ? selection[0]! : null
    const numbers = selection.map(unit => addressNumber(unit.ip))
    const first = numbers.reduce((a, b) => (b < a ? b : a))
    const last = numbers.reduce((a, b) => (b > a ? b : a))
    const isRun = last - first === BigInt(count - 1) * addressStride(block)
    const ipOf = (number: bigint) => selection[numbers.indexOf(number)]!.ip
    const total = plural(count, { one: '# address', other: '# addresses' })

    return (
        <span className={'min-w-0 [overflow-wrap:anywhere]'}>
            <span className={'text-foreground font-medium'}>
                {only
                    ? fullAddress(block, only.ip)
                    : isRun
                      ? `${ipOf(first)} – ${shortAddress(block, ipOf(last))}`
                      : total}
            </span>
            {only ? (
                <>
                    {' · '}
                    {i18n._(STATE_LABELS[only.state])}
                    {(only.serverName ?? only.note) && (
                        <>
                            {' · '}
                            <bdi>{only.serverName ?? only.note}</bdi>
                        </>
                    )}
                </>
            ) : (
                isRun && ` · ${total}`
            )}
        </span>
    )
}

/**
 * How full the block is, and the addresses themselves as a map, above the
 * list. The block's identity sits under the page heading; this card is only
 * about its space.
 *
 * The footer is where addresses are taken. With nothing selected, Reserve and
 * Assign start on the next free one; a selection swaps them for its own actions.
 */
const AddressBlockCard = ({
    block,
    mutate,
    view,
    onViewChange,
    map,
    isMapError,
    onRetryMap,
    onMove,
    onFound,
    selection,
    onSelectionChange,
    stateFilter,
    onStateFilterChange,
}: Props) => {
    const capacity = block ? addressCapacity(block.capacity) : null
    const canManage = useAdminPermission('address-block-groups.manage')
    const [isAssigning, setIsAssigning] = useState(false)
    // Set by Reserve address, so its note is ready to type in. Picking squares leaves focus on the map.
    const [autoFocusNote, setAutoFocusNote] = useState(false)
    const only = selection.length === 1 ? selection[0]! : null
    const isPicking = view === 'map' && selection.length > 0

    const select = (units: AddressMapUnit[]) => {
        setAutoFocusNote(false)
        onSelectionChange(units)
    }

    const reserveNext = (ip: string) => {
        onViewChange('map')
        onMove(ip)
        setAutoFocusNote(true)
        onSelectionChange([
            {
                ip,
                state: 'available',
                addressId: null,
                serverName: null,
                note: null,
            },
        ])
    }

    const ungenerated = i18n.number(capacity?.ungenerated ?? 0)
    const total = i18n.number(capacity?.total ?? 0)

    return (
        <Card>
            <CardHeader>
                <CardTitle>
                    <Trans>Address space</Trans>
                </CardTitle>
                {/* An on-demand block's list is only what it has handed out, so it goes under the
                    map rather than in place of it. */}
                {capacity && !capacity.isSparse && (
                    <CardAction>
                        <SegmentedControl<AddressBlockView>
                            size={'sm'}
                            value={view}
                            onValueChange={onViewChange}
                            aria-label={t`Show addresses as a map or a list`}
                        >
                            <SegmentedControlItem value={'map'}>
                                <Trans>Map</Trans>
                            </SegmentedControlItem>
                            <SegmentedControlItem value={'list'}>
                                <Trans>List</Trans>
                            </SegmentedControlItem>
                        </SegmentedControl>
                    </CardAction>
                )}
            </CardHeader>
            <CardContent variant={'flush'} className={'overflow-hidden'}>
                {block && capacity ? (
                    <>
                        <AddressSpaceSummary
                            capacity={block.capacity}
                            columns={capacity.isSparse ? 4 : 5}
                            tiles={[
                                {
                                    label: t`Usable`,
                                    value:
                                        capacity.usable === null
                                            ? t`On demand`
                                            : i18n.number(capacity.usable),
                                },
                                {
                                    label: t`Assigned`,
                                    kind: 'assigned',
                                    value: i18n.number(
                                        block.capacity.assignedCount
                                    ),
                                },
                                {
                                    label: t`Reserved`,
                                    kind: 'reserved',
                                    value: i18n.number(
                                        block.capacity.reservedCount
                                    ),
                                },
                                {
                                    label: t`System`,
                                    kind: 'system',
                                    value: i18n.number(
                                        block.capacity.systemCount
                                    ),
                                },
                                // On demand, this would only count addresses that were used before.
                                ...(capacity.isSparse
                                    ? []
                                    : [
                                          {
                                              label: t`Free`,
                                              kind: 'available' as const,
                                              value: i18n.number(capacity.free),
                                          },
                                      ]),
                            ]}
                        />
                        {view === 'map' && (
                            <div
                                className={
                                    'p-4 shadow-[inset_0_1px_0_var(--hairline)]'
                                }
                            >
                                {map ? (
                                    <AddressMap
                                        block={block}
                                        map={map}
                                        onMove={onMove}
                                        onFound={onFound}
                                        selection={selection}
                                        onSelectionChange={select}
                                        stateFilter={stateFilter}
                                        onStateFilterChange={
                                            onStateFilterChange
                                        }
                                    />
                                ) : isMapError ? (
                                    <CollectionErrorState
                                        onRetry={onRetryMap}
                                    />
                                ) : (
                                    <Skeleton className={'h-44 w-full'} />
                                )}
                            </div>
                        )}
                    </>
                ) : (
                    <div className={'flex flex-col gap-3 p-4'}>
                        <Skeleton className={'h-5 w-full'} />
                        <Skeleton className={'h-10 w-full'} />
                    </div>
                )}
            </CardContent>
            <CardFooter>
                {/* Keyed, or React turns one set of buttons into the other and their colors fade across. */}
                {block && isPicking ? (
                    <Fragment key={'picking'}>
                        <SelectionSummary block={block} selection={selection} />
                        <span
                            className={
                                'ml-auto flex flex-wrap items-center gap-2 max-sm:w-full'
                            }
                        >
                            <Can permission={'address-block-groups.manage'}>
                                {only &&
                                    (only.state === 'available' ||
                                        only.state === 'ungenerated') && (
                                        <Button
                                            variant={'outline'}
                                            onClick={() => setIsAssigning(true)}
                                        >
                                            <Trans>Assign</Trans>
                                        </Button>
                                    )}
                                <AddressBulkActions
                                    selection={selection.map(unit => ({
                                        id: unit.addressId,
                                        ip: unit.ip,
                                        kind: unit.state,
                                    }))}
                                    addressBlockGroupId={
                                        block.addressBlockGroupId
                                    }
                                    addressBlockId={block.id}
                                    mutate={async () => {
                                        await mutate()
                                        select([])
                                    }}
                                    map={{
                                        autoFocusNote,
                                        canDelete: !block.capacity.isSparse,
                                    }}
                                />
                            </Can>
                            <Button
                                variant={'ghost'}
                                onClick={() => select([])}
                            >
                                <Trans>Clear</Trans>
                            </Button>
                        </span>
                    </Fragment>
                ) : (
                    <Fragment key={'idle'}>
                        {/* What a new block still has to do, or how to use the map. */}
                        <span className={'tabular-nums'}>
                            {!capacity
                                ? ''
                                : capacity.isSparse
                                  ? canManage &&
                                    t`Click a square, or drag across several, to choose your own.`
                                  : capacity.ungenerated > 0
                                    ? t`${ungenerated} of ${total} not generated`
                                    : plural(
                                          { count: capacity.total ?? 0 },
                                          {
                                              one: '# address generated',
                                              other: 'All # addresses generated',
                                          }
                                      )}
                        </span>
                        <Can permission={'address-block-groups.manage'}>
                            <span
                                className={
                                    'ml-auto flex flex-wrap items-center justify-end gap-2'
                                }
                            >
                                <GenerateAddressesModal
                                    block={block}
                                    mutate={mutate}
                                />
                                <Button
                                    variant={'outline'}
                                    disabled={!map?.nextFree}
                                    onClick={() =>
                                        map?.nextFree &&
                                        reserveNext(map.nextFree)
                                    }
                                >
                                    <Trans>Reserve address</Trans>
                                </Button>
                                <Button
                                    disabled={!map}
                                    onClick={() => setIsAssigning(true)}
                                >
                                    <Trans>Assign address</Trans>
                                </Button>
                            </span>
                        </Can>
                    </Fragment>
                )}
            </CardFooter>
            <AssignAddressModal
                block={block}
                open={isAssigning}
                onOpenChange={setIsAssigning}
                address={
                    (isPicking ? only?.ip : undefined) ?? map?.nextFree ?? null
                }
                mutate={async () => {
                    await mutate()
                    select([])
                }}
            />
        </Card>
    )
}

export default AddressBlockCard
