import useAdminPermission from '@/features/auth/use-admin-permission.ts'
import ImageMark from '@/features/images/components/ImageMark.tsx'
import { preloadServer, useServer } from '@/features/servers/admin/api.ts'
import useTitle from '@/hooks/use-title.ts'
import { processAxiosError, requireNumericIds } from '@/utils/http.ts'
import { msg } from '@lingui/core/macro'
import {
    IconActivity,
    IconAdjustmentsHorizontal,
    IconArrowUpRight,
    IconDatabase,
    IconLayoutGrid,
    IconNetwork,
    IconServer,
} from '@tabler/icons-react'
import { Outlet, createFileRoute } from '@tanstack/react-router'

import AppLayout from '@/components/layouts/AppLayout.tsx'

import { SidebarNav } from '@/components/ui/Navigation/Navigation.types.ts'

const ServerLayout = () => {
    const { serverId } = Route.useParams()
    const { data: server } = useServer(Number(serverId))
    const canReadLog = useAdminPermission('audit-logs.read')
    useTitle(server?.name)

    const nav: SidebarNav = {
        key: `admin-server:${serverId}`,
        back: { label: msg`Servers`, to: '/admin/servers' },
        context: {
            title: server?.name ?? msg`Server`,
            subtitle: server?.hostname,
            icon: IconServer,
            // The OS logo of the image it was installed from, when that has one.
            mark: server?.image?.icon ? (
                <ImageMark icon={server.image.icon} name={server.image.name} />
            ) : undefined,
            to: `/admin/servers/${serverId}`,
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
                          label: msg`Client`,
                          items: [
                              {
                                  icon: IconArrowUpRight,
                                  label: msg`Client dashboard`,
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
