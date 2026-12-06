import { addressCapacity } from '@/features/ipam/capacity.ts'
import AddressSpaceSummary from '@/features/ipam/components/AddressSpaceSummary.tsx'
import { AddressBlockGroup } from '@/types/address-block-group.ts'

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
    const view = group ? addressCapacity(group.capacity) : null

    return (
        <Card>
            <CardHeader>
                <CardTitle>Address space</CardTitle>
            </CardHeader>
            <CardContent variant={'flush'} className={'overflow-hidden'}>
                {group && view ? (
                    <AddressSpaceSummary
                        capacity={group.capacity}
                        columns={6}
                        tiles={[
                            {
                                label: 'Blocks',
                                value: group.addressBlocksCount,
                            },
                            { label: 'Nodes', value: group.nodesCount },
                            {
                                label: 'Assigned',
                                kind: 'assigned',
                                value: group.capacity.assignedCount.toLocaleString(),
                            },
                            {
                                label: 'Reserved',
                                kind: 'reserved',
                                value: group.capacity.reservedCount.toLocaleString(),
                            },
                            {
                                label: 'System',
                                kind: 'system',
                                value: group.capacity.systemCount.toLocaleString(),
                            },
                            {
                                label: 'Free',
                                kind: 'available',
                                value: view.free.toLocaleString(),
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
