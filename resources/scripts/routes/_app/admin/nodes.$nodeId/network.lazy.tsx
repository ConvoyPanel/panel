import CreateNetworkModal from '@/features/nodes/components/Network/CreateNetworkModal.tsx'
import DeleteNetworkInterfaceModal from '@/features/nodes/components/Network/DeleteNetworkInterfaceModal.tsx'
import DeleteVlanModal from '@/features/nodes/components/Network/DeleteVlanModal.tsx'
import EditNetworkInterfaceModal from '@/features/nodes/components/Network/EditNetworkInterfaceModal.tsx'
import NetworkInterfaceCard from '@/features/nodes/components/Network/NetworkInterfaceCard.tsx'
import VlanFormModal from '@/features/nodes/components/Network/VlanFormModal.tsx'
import { useNetworkInterfaces } from '@/features/nodes/network-interfaces/api.ts'
import { IconWifiOff } from '@tabler/icons-react'
import { createLazyFileRoute } from '@tanstack/react-router'

import { Card, CardContent } from '@/components/ui/Card'
import {
    CollectionErrorState,
    SimpleEmptyState,
} from '@/components/ui/EmptyStates'
import { PageToolbar } from '@/components/ui/PageToolbar'
import Skeleton from '@/components/ui/Skeleton.tsx'
import { Heading } from '@/components/ui/Typography'

export const Route = createLazyFileRoute('/_app/admin/nodes/$nodeId/network')({
    component: NodeNetwork,
})

function NodeNetwork() {
    const {
        data: interfaces,
        isLoading,
        isError,
        refetch,
    } = useNetworkInterfaces()

    return (
        <>
            <Heading>Network</Heading>
            {Boolean(interfaces?.length) && (
                <PageToolbar actions={<CreateNetworkModal />} />
            )}
            <EditNetworkInterfaceModal />
            <DeleteNetworkInterfaceModal />
            <VlanFormModal mode={'create'} />
            <VlanFormModal mode={'edit'} />
            <DeleteVlanModal />
            {isError && !interfaces ? (
                <Card>
                    <CardContent>
                        <CollectionErrorState onRetry={refetch} />
                    </CardContent>
                </Card>
            ) : isLoading ? (
                <div className={'flex flex-col gap-2 @md:gap-4'}>
                    {Array.from({ length: 4 }).map((_, index) => (
                        <Skeleton key={index} className={'h-24'} />
                    ))}
                </div>
            ) : interfaces?.length === 0 ? (
                <Card>
                    <CardContent>
                        <SimpleEmptyState
                            icon={IconWifiOff}
                            title={'No network interfaces'}
                            description={
                                'Add a network interface to connect servers on this node.'
                            }
                            action={<CreateNetworkModal />}
                        />
                    </CardContent>
                </Card>
            ) : (
                // Framed rather than a stack of cards: a node usually has one
                // or two interfaces, and one card per interface makes a page of
                // mostly padding. The frame owns the rows, so the list reads as
                // one object whether it holds one bridge or fifteen.
                <Card>
                    <CardContent variant={'flush'} className={'divide-y'}>
                        {interfaces?.map(networkInterface => (
                            <NetworkInterfaceCard
                                key={networkInterface.id}
                                interface={networkInterface}
                            />
                        ))}
                    </CardContent>
                </Card>
            )}
        </>
    )
}
