import Can from '@/features/auth/components/Can.tsx'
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
import { CollectionErrorState } from '@/components/ui/EmptyStates'
import ListPage from '@/components/ui/ListPage'
import { PageToolbar } from '@/components/ui/PageToolbar'

// A fragment, so the toolbar and the empty state wrap the two buttons onto
// separate lines on a phone instead of pushing one off the edge.
const NetworkActions = () => (
    <Can permission='nodes.manage'>
        <CreateNatNetworkModal />
        <CreateNetworkModal />
    </Can>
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
    const { data: interfaces, isError, refetch } = useNetworkInterfaces()
    const { nodeId } = Route.useParams()
    const { data: bridges } = useNodeBridges(Number(nodeId))
    useRefetchStaleInterfaces(Number(nodeId), interfaces, bridges)

    return (
        <ListPage
            title={<Trans>Network</Trans>}
            count={interfaces?.length}
            isLoading={!interfaces && !isError}
            empty={{
                illustration: 'network',
                permission: 'nodes.manage',
                title: t`No network interfaces`,
                description: t`Add a network interface on this node.`,
                action: <NetworkActions />,
            }}
            dialogs={<NetworkDialogs />}
        >
            <PageToolbar actions={<NetworkActions />} />
            {isError && !interfaces ? (
                <Card>
                    <CardContent>
                        <CollectionErrorState onRetry={refetch} />
                    </CardContent>
                </Card>
            ) : (
                <NetworkInterfaceTable
                    interfaces={interfaces}
                    bridges={bridges}
                />
            )}
        </ListPage>
    )
}

export const Route = createLazyFileRoute('/_app/admin/nodes/$nodeId/network')({
    component: NodeNetwork,
})
