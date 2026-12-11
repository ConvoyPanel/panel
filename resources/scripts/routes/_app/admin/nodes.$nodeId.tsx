import { preloadNode, useNode } from '@/features/nodes/api.ts'
import useTitle from '@/hooks/use-title.ts'
import { processAxiosError, requireNumericIds } from '@/utils/http.ts'
import {
    IconAdjustmentsHorizontal,
    IconDatabase,
    IconHistory,
    IconLayoutGrid,
    IconNetwork,
    IconServer,
    IconWorld,
} from '@tabler/icons-react'
import { Outlet, createFileRoute } from '@tanstack/react-router'

import AppLayout from '@/components/layouts/AppLayout.tsx'

import { SidebarNav } from '@/components/ui/Navigation/Navigation.types.ts'

const NodeLayout = () => {
    const { nodeId } = Route.useParams()
    const { data: node } = useNode(Number(nodeId))
    useTitle(node?.displayName)

    const nav: SidebarNav = {
        key: `admin-node:${nodeId}`,
        back: { label: 'Nodes', to: '/admin/nodes' },
        context: {
            title: node?.displayName ?? 'Node',
            subtitle: node?.fqdn,
            icon: IconServer,
            to: `/admin/nodes/${nodeId}`,
        },
        groups: [
            {
                items: [
                    {
                        icon: IconLayoutGrid,
                        label: 'Overview',
                        path: `/admin/nodes/${nodeId}`,
                        activeOptions: {
                            exact: true,
                        },
                    },
                    {
                        icon: IconServer,
                        label: 'Servers',
                        path: `/admin/nodes/${nodeId}/servers`,
                    },
                ],
            },
            {
                label: 'Resources',
                items: [
                    {
                        icon: IconDatabase,
                        label: 'Storages',
                        path: `/admin/nodes/${nodeId}/storages`,
                    },
                    {
                        icon: IconNetwork,
                        label: 'Network',
                        path: `/admin/nodes/${nodeId}/network`,
                    },
                    {
                        icon: IconWorld,
                        label: 'IPAM',
                        path: `/admin/nodes/${nodeId}/ipam`,
                    },
                ],
            },
            {
                label: 'Configuration',
                items: [
                    {
                        icon: IconHistory,
                        label: 'Backup policies',
                        path: `/admin/nodes/${nodeId}/backup-policies`,
                    },
                    {
                        icon: IconAdjustmentsHorizontal,
                        label: 'Settings',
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
        title: 'Dashboard',
    },
})
