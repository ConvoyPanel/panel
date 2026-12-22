import { useUser } from '@/features/auth/api.ts'
import ImageMark from '@/features/images/components/ImageMark.tsx'
import {
    preloadServer,
    useAddresses,
    useServer,
} from '@/features/servers/detail/api.ts'
import useTitle from '@/hooks/use-title.ts'
import { AddressVersion } from '@/types/address.ts'
import { processAxiosError } from '@/utils/http.ts'
import { msg } from '@lingui/core/macro'
import {
    IconActivity,
    IconArrowUpRight,
    IconChartLine,
    IconDatabase,
    IconDisc,
    IconHistory,
    IconLayoutGrid,
    IconLock,
    IconRefresh,
    IconServer,
    IconShield,
    IconUsers,
    IconWorld,
} from '@tabler/icons-react'
import { Outlet, createFileRoute } from '@tanstack/react-router'
import { Suspense, lazy } from 'react'

import AppLayout from '@/components/layouts/AppLayout.tsx'

import {
    type Route as NavRoute,
    SidebarNav,
} from '@/components/ui/Navigation/Navigation.types.ts'
import Spinner from '@/components/ui/Spinner.tsx'

const InstallingServer = lazy(
    () =>
        import('@/features/servers/components/client/Status/InstallingServer.tsx')
)
const SuspendedServer = lazy(
    () =>
        import('@/features/servers/components/client/Status/SuspendedServer.tsx')
)
const DeferredOSSelection = lazy(
    () =>
        import('@/features/servers/components/client/Status/DeferredOSSelection.tsx')
)

const ServerLayout = () => {
    const { serverUuid } = Route.useParams()
    const { data: server } = useServer(serverUuid)
    const { data: user } = useUser()
    // The overview's address card reads the same query, so on the overview this
    // costs nothing; elsewhere it is one cached request per server.
    const { data: addresses } = useAddresses(serverUuid)
    useTitle(server?.name)

    // The sidebar's identifying line: the first IPv4 address, else the first
    // address, else the hostname until (or unless) there are any.
    const primaryIp =
        addresses?.find(address => address.version === AddressVersion.IPv4)
            ?.ip ?? addresses?.[0]?.ip

    /*
     * A tab the account cannot open is left out rather than disabled. The owner and an operator
     * are handed the whole catalog by the API, so this only ever removes anything for a sub-user,
     * and the endpoints behind each tab refuse independently -- this is the nav agreeing with
     * them rather than the gate itself.
     *
     * While the payload is still loading there is nothing to filter against, so everything shows.
     */
    const can = (...permissions: App.Enums.Server.ServerPermission[]) =>
        server === undefined ||
        permissions.some(permission => server.permissions.includes(permission))

    const only = (allowed: boolean, ...items: NavRoute[]): NavRoute[] =>
        allowed ? items : []

    const nav: SidebarNav = {
        key: `server:${serverUuid}`,
        back: { label: msg`Servers`, to: '/' },
        context: {
            title: server?.name ?? msg`Server`,
            subtitle: primaryIp ?? server?.hostname,
            icon: IconServer,
            // The OS logo of the image it was installed from, when that has one.
            mark: server?.image?.icon ? (
                <ImageMark icon={server.image.icon} name={server.image.name} />
            ) : undefined,
            to: `/servers/${serverUuid}`,
        },
        groups: [
            {
                label: msg`Server`,
                items: [
                    {
                        icon: IconLayoutGrid,
                        label: msg`Overview`,
                        path: `/servers/${serverUuid}`,
                        activeOptions: { exact: true },
                    },
                    ...only(can('statistics.read'), {
                        icon: IconChartLine,
                        label: msg`Graphs`,
                        path: `/servers/${serverUuid}/graphs`,
                    }),
                    ...only(can('activity.read'), {
                        icon: IconActivity,
                        label: msg`Activity`,
                        path: `/servers/${serverUuid}/activity`,
                    }),
                ],
            },
            {
                label: msg`Storage and network`,
                items: [
                    ...only(can('backup.read'), {
                        icon: IconHistory,
                        label: msg`Backups`,
                        path: `/servers/${serverUuid}/backups`,
                    }),
                    ...only(can('settings.media'), {
                        icon: IconDisc,
                        label: msg`ISO library`,
                        path: `/servers/${serverUuid}/iso-library`,
                    }),
                    ...only(can('settings.boot-order', 'settings.reinstall'), {
                        icon: IconDatabase,
                        label: msg`Storage`,
                        path: `/servers/${serverUuid}/storage`,
                    }),
                    ...only(can('settings.network'), {
                        icon: IconWorld,
                        label: msg`Networking`,
                        path: `/servers/${serverUuid}/networking`,
                    }),
                    ...only(can('firewall.read'), {
                        icon: IconShield,
                        label: msg`Firewall`,
                        path: `/servers/${serverUuid}/firewall`,
                    }),
                ],
            },
            {
                label: msg`Configuration`,
                items: [
                    ...only(can('settings.auth'), {
                        icon: IconLock,
                        label: msg`Security`,
                        path: `/servers/${serverUuid}/security`,
                    }),
                    ...only(can('settings.reinstall'), {
                        icon: IconRefresh,
                        label: msg`Rebuild`,
                        path: `/servers/${serverUuid}/rebuild`,
                    }),
                    // Owner only, and not delegable: a permission to grant permissions would be
                    // a permission to grant every permission.
                    ...only(server?.isOwner !== false, {
                        icon: IconUsers,
                        label: msg`Sharing`,
                        path: `/servers/${serverUuid}/sharing`,
                    }),
                ],
            },
            // The admin side is keyed by the numeric id, not the uuid this route
            // carries, so the jump has to wait for the server to load. Gated on
            // the permission that opens that screen, because a customer has
            // nothing to land on over there.
            ...(user?.adminPermissions?.includes('servers.read') && server
                ? [
                      {
                          label: msg`Admin`,
                          items: [
                              {
                                  icon: IconArrowUpRight,
                                  label: msg`Manage in admin`,
                                  path: `/admin/servers/${server.id}`,
                              },
                          ],
                      },
                  ]
                : []),
        ],
    }

    const isInstalling =
        server?.lifecycle === 'installing' ||
        server?.lifecycle === 'install_failed' ||
        server?.lifecycle === 'restoring_backup' ||
        server?.lifecycle === 'deleting'
    const isDeferred = server?.lifecycle === 'deferred_os_selection'
    // Its own axis, read from its own field -- a suspended server also has a
    // lifecycle, and the two can be true at once.
    const isSuspended = server?.suspendedAt != null

    return (
        <AppLayout routes={nav}>
            <Suspense
                fallback={
                    <div className={'flex justify-center py-16'}>
                        <Spinner className={'size-6'} />
                    </div>
                }
            >
                {/* Suspension wins over the lifecycle screens, matching the
                    API: a suspended server refuses every request regardless of
                    the stage it is in, so showing install progress it cannot
                    act on would just be a dead end. */}
                {isSuspended ? (
                    <SuspendedServer />
                ) : isDeferred ? (
                    <DeferredOSSelection server={server} />
                ) : isInstalling ? (
                    <InstallingServer server={server} />
                ) : (
                    <Outlet />
                )}
            </Suspense>
        </AppLayout>
    )
}

export const Route = createFileRoute('/_app/servers/$serverUuid')({
    loader: ({ params: { serverUuid } }) =>
        preloadServer(serverUuid).catch(processAxiosError),
    component: ServerLayout,
    staticData: {
        title: msg`Dashboard`,
    },
})
