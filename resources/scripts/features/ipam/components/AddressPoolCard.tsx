import { addressCapacity } from '@/features/ipam/capacity.ts'
import AddressSpaceSummary from '@/features/ipam/components/AddressSpaceSummary.tsx'
import { AddressBlockGroup } from '@/types/address-block-group.ts'
import { Trans, useLingui } from '@lingui/react/macro'

import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/Card'
import Skeleton from '@/components/ui/Skeleton.tsx'

interface Props {
    group: AddressBlockGroup | undefined
}

/**
 * How full the block group is, on the page that is about it: the in-use meter
 * and the counts behind it, laid out like the Node board's Allocation card.
 */
const AddressPoolCard = ({ group }: Props) => {
    const { t, i18n } = useLingui()
    const view = group ? addressCapacity(group.capacity) : null

    return (
        <Card>
            <CardHeader>
                <CardTitle>
                    <Trans>Address space</Trans>
                </CardTitle>
            </CardHeader>
            <CardContent variant={'flush'} className={'overflow-hidden'}>
                {group && view ? (
                    <AddressSpaceSummary
                        capacity={group.capacity}
                        columns={6}
                        tiles={[
                            {
                                label: t`Blocks`,
                                value: group.addressBlocksCount,
                            },
                            { label: t`Nodes`, value: group.nodesCount },
                            {
                                label: t`Assigned`,
                                kind: 'assigned',
                                value: i18n.number(
                                    group.capacity.assignedCount
                                ),
                            },
                            {
                                label: t`Reserved`,
                                kind: 'reserved',
                                value: i18n.number(
                                    group.capacity.reservedCount
                                ),
                            },
                            {
                                label: t`System`,
                                kind: 'system',
                                value: i18n.number(group.capacity.systemCount),
                            },
                            {
                                label: t`Free`,
                                kind: 'available',
                                value: i18n.number(view.free),
                            },
                        ]}
                    />
                ) : (
                    <div className={'flex flex-col gap-3 p-4'}>
                        <Skeleton className={'h-5 w-full'} />
                        <Skeleton className={'h-10 w-full'} />
                    </div>
                )}
            </CardContent>
        </Card>
    )
}

export default AddressPoolCard
