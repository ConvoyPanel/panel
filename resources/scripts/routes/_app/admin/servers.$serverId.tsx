import useAdminPermission from '@/features/auth/use-admin-permission.ts'
import ImageMark from '@/features/images/components/ImageMark.tsx'
import { preloadServer, useServer } from '@/features/servers/admin/api.ts'
import ServerStatusDot from '@/features/servers/components/ServerStatusDot.tsx'
import { isDeploying } from '@/features/servers/components/admin/detail/DeploymentProgressCard.tsx'
import NodeUnreachableNotice from '@/features/servers/components/client/Status/NodeUnreachableNotice.tsx'
import useTitle from '@/hooks/use-title.ts'
import { isolate } from '@/utils/bidi.ts'
import {
    isNotFoundError,
    processAxiosError,
    requireNumericIds,
} from '@/utils/http.ts'
import { msg } from '@lingui/core/macro'
import { useLingui } from '@lingui/react/macro'
import {
    IconActivity,
    IconAdjustmentsHorizontal,
    IconArrowUpRight,
    IconDatabase,
    IconLayoutGrid,
    IconNetwork,
    IconServer,
} from '@tabler/icons-react'
import { Outlet, createFileRoute, useNavigate } from '@tanstack/react-router'
import { useEffect } from 'react'

import AppLayout from '@/components/layouts/AppLayout.tsx'

import { SidebarNav } from '@/components/ui/Navigation/Navigation.types.ts'
import { toast } from '@/components/ui/Toast'

const ServerLayout = () => {
    const { serverId } = Route.useParams()
    const { t } = useLingui()
    const navigate = useNavigate()
    // Every page below reads this server, so polling it here keeps them all up
    // to date: closely while something runs, and now and then otherwise.
    const { data: server, error } = useServer(Number(serverId), {
        refetchInterval: ({ state }) =>
            isNotFoundError(state.error)
                ? false
                : state.data && isDeploying(state.data.lifecycle)
                  ? 5_000
                  : 30_000,
        refetchOnWindowFocus: true,
    })
    const canReadLog = useAdminPermission('audit-logs.read')
    useTitle(server?.name)

    // It was deleted while the page was open.
    const isGone = isNotFoundError(error)
    const name = isolate(server?.name ?? '')
    useEffect(() => {
        if (!isGone) return

        toast.add({ title: t`${name} was deleted` })
        void navigate({ to: '/admin/servers', replace: true })
    }, [isGone])

    const nav: SidebarNav = {
        key: `admin-server:${serverId}`,
        back: { label: msg`Servers`, to: '/admin/servers' },
        context: {
            title: server?.name ?? msg`Server`,
            subtitle: server?.address ?? server?.hostname,
            icon: IconServer,
            // The OS logo of the image it was installed from, when that has one.
            mark: server?.image?.icon ? (
                <ImageMark icon={server.image.icon} name={server.image.name} />
            ) : undefined,
            to: `/admin/servers/${serverId}`,
            status: server && <ServerStatusDot server={server} isAdmin />,
        },
        groups: [
            {
                items: [
                    {
                        icon: IconLayoutGrid,
                        label: msg`Overview`,
                        path: `/admin/servers/${serverId}`,
                        activeOptions: {
                            exact: true,
                        },
                    },
                    ...(canReadLog
                        ? [
                              {
                                  icon: IconActivity,
                                  label: msg`Activity`,
                                  path: `/admin/servers/${serverId}/activity`,
                              },
                          ]
                        : []),
                ],
            },
            {
                label: msg`Storage`,
                items: [
                    {
                        icon: IconDatabase,
                        label: msg`Disks`,
                        path: `/admin/servers/${serverId}/disks`,
                    },
                ],
            },
            {
                label: msg`Configuration`,
                items: [
                    {
                        icon: IconAdjustmentsHorizontal,
                        label: msg`Build & limits`,
                        path: `/admin/servers/${serverId}/settings`,
                    },
                    {
                        icon: IconNetwork,
                        label: msg`IP addresses`,
                        path: `/admin/servers/${serverId}/addresses`,
                    },
                ],
            },
            // Mirror of the client sidebar's "Manage in Admin". The client route
            // is keyed by uuid, which only arrives with the loaded server. Every
            // route under /admin is root-admin only, and the server policy lets a
            // root admin through for any server, so this never dead-ends.
            ...(server
                ? [
                      {
                          label: msg`Customer`,
                          items: [
                              {
                                  icon: IconArrowUpRight,
                                  label: msg`Customer view`,
                                  path: `/servers/${server.uuid}`,
                              },
                          ],
                      },
                  ]
                : []),
        ],
    }

    return (
        <AppLayout routes={nav}>
            {server?.isNodeUnreachable && (
                <NodeUnreachableNotice nodeId={server.nodeId} />
            )}
            <Outlet />
        </AppLayout>
    )
}

export const Route = createFileRoute('/_app/admin/servers/$serverId')({
    beforeLoad: ({ params }) => requireNumericIds(params.serverId),
    loader: ({ params: { serverId } }) =>
        preloadServer(Number(serverId)).catch(processAxiosError),
    component: ServerLayout,
    staticData: {
        title: msg`Server`,
    },
})
