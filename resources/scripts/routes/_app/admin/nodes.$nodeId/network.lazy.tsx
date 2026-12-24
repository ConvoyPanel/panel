import BlockAccessDialog from '@/features/nodes/components/Network/BlockAccessDialog.tsx'
import CreateNatNetworkModal from '@/features/nodes/components/Network/CreateNatNetworkModal.tsx'
import CreateNetworkModal from '@/features/nodes/components/Network/CreateNetworkModal.tsx'
import DeleteNetworkInterfaceModal from '@/features/nodes/components/Network/DeleteNetworkInterfaceModal.tsx'
import DeleteVlanModal from '@/features/nodes/components/Network/DeleteVlanModal.tsx'
import EditNetworkInterfaceModal from '@/features/nodes/components/Network/EditNetworkInterfaceModal.tsx'
import NetworkInterfaceTable from '@/features/nodes/components/Network/NetworkInterfaceTable.tsx'
import VlanFormModal from '@/features/nodes/components/Network/VlanFormModal.tsx'
import useNetworkInterfacesModalStore from '@/features/nodes/hooks/use-network-interfaces-modal-store.ts'
import {
    useNetworkInterfaces,
    useNodeBridges,
    useRefetchStaleInterfaces,
} from '@/features/nodes/network-interfaces/api.ts'
import { useModal } from '@/hooks/create-modal-store.ts'
import { Trans, useLingui } from '@lingui/react/macro'
import { createLazyFileRoute } from '@tanstack/react-router'

import { Card, CardContent } from '@/components/ui/Card'
import {
    CollectionErrorState,
    SimpleEmptyState,
} from '@/components/ui/EmptyStates'
import { PageToolbar } from '@/components/ui/PageToolbar'
import Skeleton from '@/components/ui/Skeleton.tsx'
import { Heading } from '@/components/ui/Typography'

// A fragment, so the toolbar and the empty state wrap the two buttons onto
// separate lines on a phone instead of pushing one off the edge.
const NetworkActions = () => (
    <>
        <CreateNatNetworkModal />
        <CreateNetworkModal />
    </>
)

const BlockAccess = () => {
    const { nodeId } = Route.useParams()
    const { open, data, close } = useModal(
        useNetworkInterfacesModalStore,
        'block'
    )

    return (
        <BlockAccessDialog
            nodeId={Number(nodeId)}
            networkInterface={data}
            open={open}
            onOpenChange={open => !open && close()}
        />
    )
}

/** The dialogs the table's menus open, mounted whatever the page shows. */
const NetworkDialogs = () => (
    <>
        <BlockAccess />
        <EditNetworkInterfaceModal />
        <DeleteNetworkInterfaceModal />
        <VlanFormModal mode={'create'} />
        <VlanFormModal mode={'edit'} />
        <DeleteVlanModal />
    </>
)

const NodeNetwork = () => {
    const { t } = useLingui()
    const {
        data: interfaces,
        isLoading,
        isError,
        refetch,
    } = useNetworkInterfaces()
    const { nodeId } = Route.useParams()
    const { data: bridges } = useNodeBridges(Number(nodeId))
    useRefetchStaleInterfaces(Number(nodeId), interfaces, bridges)

    // No interfaces: the empty state is the page (Empty board).
    if (interfaces?.length === 0) {
        return (
            <>
                <SimpleEmptyState
                    page
                    illustration={'network'}
                    title={t`No network interfaces`}
                    description={t`Add a network interface on this node.`}
                    action={<NetworkActions />}
                />
                <NetworkDialogs />
            </>
        )
    }

    return (
        <>
            <Heading>
                <Trans>Network</Trans>
            </Heading>
            {interfaces && <PageToolbar actions={<NetworkActions />} />}
            <NetworkDialogs />
            {isError && !interfaces ? (
                <Card>
                    <CardContent>
                        <CollectionErrorState onRetry={refetch} />
                    </CardContent>
                </Card>
            ) : isLoading || !interfaces ? (
                <Skeleton className={'rounded-tray h-40'} />
            ) : (
                <NetworkInterfaceTable
                    interfaces={interfaces}
                    bridges={bridges}
                />
            )}
        </>
    )
}

export const Route = createLazyFileRoute('/_app/admin/nodes/$nodeId/network')({
    component: NodeNetwork,
})
