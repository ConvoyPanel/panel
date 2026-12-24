import { preloadNode, useNode } from '@/features/nodes/api.ts'
import { NodeStatusDot } from '@/features/nodes/components/NodeStatusIndicator.tsx'
import useTitle from '@/hooks/use-title.ts'
import { processAxiosError, requireNumericIds } from '@/utils/http.ts'
import { msg } from '@lingui/core/macro'
import {
    IconAdjustmentsHorizontal,
    IconDatabase,
    IconLayoutGrid,
    IconNetwork,
    IconServer,
    IconShieldCheck,
    IconWorld,
} from '@tabler/icons-react'
import { Outlet, createFileRoute } from '@tanstack/react-router'

import AppLayout from '@/components/layouts/AppLayout.tsx'

import { SidebarNav } from '@/components/ui/Navigation/Navigation.types.ts'

const NodeLayout = () => {
    const { nodeId } = Route.useParams()
    const { data: node } = useNode(Number(nodeId), { live: true })
    useTitle(node?.displayName)

    const nav: SidebarNav = {
        key: `admin-node:${nodeId}`,
        back: { label: msg`Nodes`, to: '/admin/nodes' },
        context: {
            title: node?.displayName ?? msg`Node`,
            subtitle: node?.fqdn,
            icon: IconServer,
            to: `/admin/nodes/${nodeId}`,
            status: node && <NodeStatusDot node={node} />,
        },
        groups: [
            {
                items: [
                    {
                        icon: IconLayoutGrid,
                        label: msg`Overview`,
                        path: `/admin/nodes/${nodeId}`,
                        activeOptions: {
                            exact: true,
                        },
                    },
                    {
                        icon: IconServer,
                        label: msg`Servers`,
                        path: `/admin/nodes/${nodeId}/servers`,
                    },
                ],
            },
            {
                label: msg`Resources`,
                items: [
                    {
                        icon: IconDatabase,
                        label: msg`Storages`,
                        path: `/admin/nodes/${nodeId}/storages`,
                    },
                    {
                        icon: IconNetwork,
                        label: msg`Network`,
                        path: `/admin/nodes/${nodeId}/network`,
                    },
                    {
                        icon: IconWorld,
                        label: msg`IPAM`,
                        path: `/admin/nodes/${nodeId}/ipam`,
                    },
                ],
            },
            {
                label: msg`Configuration`,
                items: [
                    {
                        icon: IconShieldCheck,
                        label: msg`Policies`,
                        path: `/admin/nodes/${nodeId}/policies`,
                    },
                    {
                        icon: IconAdjustmentsHorizontal,
                        label: msg`Settings`,
                        path: `/admin/nodes/${nodeId}/settings`,
                    },
                ],
            },
        ],
    }

    return (
        <AppLayout routes={nav}>
            <Outlet />
        </AppLayout>
    )
}

export const Route = createFileRoute('/_app/admin/nodes/$nodeId')({
    beforeLoad: ({ params }) => requireNumericIds(params.nodeId),
    loader: ({ params: { nodeId } }) =>
        preloadNode(Number(nodeId)).catch(processAxiosError),
    component: NodeLayout,
    staticData: {
        title: msg`Dashboard`,
        permission: 'nodes.read',
    },
})
