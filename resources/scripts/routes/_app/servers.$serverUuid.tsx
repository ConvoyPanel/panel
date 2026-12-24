import { useUser } from '@/features/auth/api.ts'
import ImageMark from '@/features/images/components/ImageMark.tsx'
import ServerStatusDot from '@/features/servers/components/ServerStatusDot.tsx'
import GuestMissingNotice from '@/features/servers/components/client/Status/GuestMissingNotice.tsx'
import InstallingServer from '@/features/servers/components/client/Status/InstallingServer.tsx'
import NodeUnreachableNotice from '@/features/servers/components/client/Status/NodeUnreachableNotice.tsx'
import {
    preloadServer,
    useAddresses,
    useServer,
} from '@/features/servers/detail/api.ts'
import { isUsable } from '@/features/servers/lifecycle.ts'
import useTitle from '@/hooks/use-title.ts'
import { AddressVersion } from '@/types/address.ts'
import { isNotFoundError, processAxiosError } from '@/utils/http.ts'
import { msg } from '@lingui/core/macro'
import { Trans, useLingui } from '@lingui/react/macro'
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
import {
    Link,
    Outlet,
    createFileRoute,
    useLocation,
} from '@tanstack/react-router'
import { Suspense, lazy } from 'react'

import { pollUntilNotFound } from '@/lib/query-client.ts'

import AppLayout from '@/components/layouts/AppLayout.tsx'

import { Button } from '@/components/ui/Button'
import { SimpleEmptyState } from '@/components/ui/EmptyStates'
import {
    type Route as NavRoute,
    SidebarNav,
} from '@/components/ui/Navigation/Navigation.types.ts'
import Spinner from '@/components/ui/Spinner.tsx'

const SuspendedServer = lazy(
    () =>
        import('@/features/servers/components/client/Status/SuspendedServer.tsx')
)
const DeferredOSSelection = lazy(
    () =>
        import('@/features/servers/components/client/Status/DeferredOSSelection.tsx')
)

/** What opens each page under a server, any one of them being enough. */
const pagePermissions = {
    'graphs': ['statistics.read'],
    'activity': ['activity.read'],
    'backups': ['backup.read'],
    'iso-library': ['settings.media'],
    'storage': ['settings.boot-order', 'settings.reinstall'],
    'networking': ['settings.network'],
    'firewall': ['firewall.read'],
    'security': ['settings.auth'],
    'rebuild': ['settings.reinstall'],
} satisfies Record<string, App.Enums.Server.ServerPermission[]>

type Page = keyof typeof pagePermissions

const isPage = (name: string | undefined): name is Page =>
    name !== undefined && name in pagePermissions

const ServerLayout = () => {
    const { t } = useLingui()
    const { serverUuid } = Route.useParams()
    // Polled, because staff can suspend, move or delete the server while this
    // is open, and which screen shows is read from here.
    const { data: server, error } = useServer(serverUuid, {
        refetchInterval: pollUntilNotFound(10_000),
        refetchOnWindowFocus: true,
    })
    const { data: user } = useUser()
    // `/servers/<uuid>/<page>`; undefined on the overview.
    const page = useLocation({
        select: location => location.pathname.split('/')[3],
    })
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
    const can = (page: Page) =>
        server === undefined ||
        pagePermissions[page].some(permission =>
            server.permissions.includes(permission)
        )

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
            status: server && <ServerStatusDot server={server} />,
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
                    ...only(can('graphs'), {
                        icon: IconChartLine,
                        label: msg`Graphs`,
                        path: `/servers/${serverUuid}/graphs`,
                    }),
                    ...only(can('activity'), {
                        icon: IconActivity,
                        label: msg`Activity`,
                        path: `/servers/${serverUuid}/activity`,
                    }),
                ],
            },
            {
                label: msg`Storage and network`,
                items: [
                    ...only(can('backups'), {
                        icon: IconHistory,
                        label: msg`Backups`,
                        path: `/servers/${serverUuid}/backups`,
                    }),
                    ...only(can('iso-library'), {
                        icon: IconDisc,
                        label: msg`ISO library`,
                        path: `/servers/${serverUuid}/iso-library`,
                    }),
                    ...only(can('storage'), {
                        icon: IconDatabase,
                        label: msg`Storage`,
                        path: `/servers/${serverUuid}/storage`,
                    }),
                    ...only(can('networking'), {
                        icon: IconWorld,
                        label: msg`Networking`,
                        path: `/servers/${serverUuid}/networking`,
                    }),
                    ...only(can('firewall'), {
                        icon: IconShield,
                        label: msg`Firewall`,
                        path: `/servers/${serverUuid}/firewall`,
                    }),
                ],
            },
            {
                label: msg`Configuration`,
                items: [
                    ...only(can('security'), {
                        icon: IconLock,
                        label: msg`Security`,
                        path: `/servers/${serverUuid}/security`,
                    }),
                    ...only(can('rebuild'), {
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
        ].filter(group => group.items.length > 0),
    }

    // Every other stage in which the server can't be used has a screen in place
    // of the pages, since the API refuses what they ask for. After a failed
    // install it does list and restore backups.
    const isDeferred = server?.lifecycle === 'deferred_os_selection'
    const isDeletionFailed = server?.lifecycle === 'deletion_failed'
    const isInstalling =
        server !== undefined &&
        !isUsable(server.lifecycle) &&
        !isDeferred &&
        !isDeletionFailed &&
        !(server.lifecycle === 'install_failed' && page === 'backups')
    // Its own axis, read from its own field -- a suspended server also has a
    // lifecycle, and the two can be true at once.
    const isSuspended = server?.suspendedAt != null
    // The last record stays in the cache after a 404, so the error says it.
    const isGone = isNotFoundError(error)
    // A page the nav leaves out, opened by its link. Sharing isn't delegable,
    // but an operator who manages servers can open it.
    const isDenied =
        page === 'sharing'
            ? server !== undefined &&
              !server.isOwner &&
              !user?.adminPermissions?.includes('servers.manage')
            : isPage(page) && !can(page)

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
                {isGone ? (
                    <SimpleEmptyState
                        page
                        illustration={'server'}
                        title={t`Server not found`}
                        description={t`It was deleted, or you no longer have access to it.`}
                        action={
                            <Button asChild>
                                <Link to={'/'}>
                                    <Trans>Go to servers</Trans>
                                </Link>
                            </Button>
                        }
                    />
                ) : isSuspended ? (
                    <SuspendedServer />
                ) : isDeferred ? (
                    <DeferredOSSelection server={server} />
                ) : isDeletionFailed ? (
                    <SimpleEmptyState
                        page
                        illustration={'server'}
                        title={t`This server is being deleted`}
                        description={t`Contact your provider if you didn't expect that.`}
                    />
                ) : isInstalling ? (
                    <>
                        {server?.isNodeUnreachable && <NodeUnreachableNotice />}
                        <InstallingServer server={server} />
                    </>
                ) : isDenied ? (
                    <SimpleEmptyState
                        page
                        illustration={'shield'}
                        title={t`You don't have access to this page`}
                        description={t`The server's owner can give you access.`}
                    />
                ) : (
                    <>
                        {server?.isGuestMissing ? (
                            <GuestMissingNotice />
                        ) : (
                            server?.isNodeUnreachable && (
                                <NodeUnreachableNotice />
                            )
                        )}
                        <Outlet />
                    </>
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
