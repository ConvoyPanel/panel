import { addressCapacity } from '@/features/ipam/capacity.ts'
import AddressMap from '@/features/ipam/components/AddressBlock/AddressMap.tsx'
import AssignAddressModal from '@/features/ipam/components/AddressBlock/AssignAddressModal.tsx'
import GenerateAddressesModal from '@/features/ipam/components/AddressBlock/GenerateAddressesModal.tsx'
import { blockLabel } from '@/features/ipam/components/AddressBlock/blockCidr.ts'
import AddressSpaceSummary from '@/features/ipam/components/AddressSpaceSummary.tsx'
import { AddressBlock } from '@/types/address-block.ts'
import { AddressMap as AddressMapPayload } from '@/types/address-map.ts'
import { PaginatedAddresses } from '@/types/address.ts'
import { Mutator } from '@/types/query.ts'
import { i18n } from '@lingui/core'
import { plural, t } from '@lingui/core/macro'
import { Trans } from '@lingui/react/macro'
import { ReactNode } from 'react'

import { Button } from '@/components/ui/Button'
import {
    Card,
    CardAction,
    CardContent,
    CardFooter,
    CardHeader,
    CardTitle,
} from '@/components/ui/Card'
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
    selectedIds: number[]
    onSelectedIdsChange: (ids: number[]) => void
    /** Shared with the list's faceted filter — one filter, two renderings. */
    stateFilter: string[]
    onStateFilterChange: (states: string[]) => void
    /** Rendered under the map while it has a selection — the same actions the table's bar offers. */
    bulkActions: ReactNode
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

/**
 * How full the block is, and the addresses themselves as a map, above the
 * list. The block's identity sits under the page heading; this card is only
 * about its space.
 */
const AddressBlockCard = ({
    block,
    mutate,
    view,
    onViewChange,
    map,
    selectedIds,
    onSelectedIdsChange,
    stateFilter,
    onStateFilterChange,
    bulkActions,
}: Props) => {
    const capacity = block ? addressCapacity(block.capacity) : null
    const canDrawMap = !!map && !map.sparse && !map.tooLarge
    const ungenerated = i18n.number(capacity?.ungenerated ?? 0)
    const total = i18n.number(capacity?.total ?? 0)

    return (
        <Card>
            <CardHeader>
                <CardTitle>
                    <Trans>Address space</Trans>
                </CardTitle>
                {/* Only offered when there is a map to show: a sparse or
                    oversized block has no grid, and a switch that leads to an
                    explanation is worse than no switch. */}
                {block && canDrawMap && (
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
                            columns={5}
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
                                {
                                    label: t`Free`,
                                    kind: 'available',
                                    value: i18n.number(capacity.free),
                                },
                            ]}
                        />
                        {view === 'map' && canDrawMap && (
                            <div
                                className={
                                    'p-4 shadow-[inset_0_1px_0_var(--hairline)]'
                                }
                            >
                                <AddressMap
                                    map={map}
                                    selectedIds={selectedIds}
                                    onSelectedIdsChange={onSelectedIdsChange}
                                    stateFilter={stateFilter}
                                    onStateFilterChange={onStateFilterChange}
                                />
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
            {/* A map selection borrows the footer rather than adding a second
                bar beside the table's floating one. */}
            <CardFooter>
                {/* Generation status, and the reason the button beside it is
                    disabled when it is. */}
                <span className={'tabular-nums'}>
                    {!capacity
                        ? ''
                        : capacity.isSparse
                          ? t`Addresses are created as they are assigned`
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
                {selectedIds.length > 0 && view === 'map' ? (
                    <span
                        className={'ml-auto flex flex-wrap items-center gap-2'}
                    >
                        <span
                            className={
                                'text-foreground font-medium tabular-nums'
                            }
                        >
                            {plural(
                                { count: selectedIds.length },
                                {
                                    one: '# selected',
                                    other: '# selected',
                                }
                            )}
                        </span>
                        {bulkActions}
                        <Button
                            variant={'ghost'}
                            onClick={() => onSelectedIdsChange([])}
                        >
                            <Trans>Clear</Trans>
                        </Button>
                    </span>
                ) : (
                    <span className={'ml-auto flex items-center gap-2'}>
                        <GenerateAddressesModal block={block} mutate={mutate} />
                        <AssignAddressModal block={block} mutate={mutate} />
                    </span>
                )}
            </CardFooter>
        </Card>
    )
}

export default AddressBlockCard
