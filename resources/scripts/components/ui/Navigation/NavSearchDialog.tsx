import { useUser } from '@/features/auth/api.ts'
import { nodeQueries } from '@/features/nodes/api.ts'
import { serverQueries as adminServerQueries } from '@/features/servers/admin/api.ts'
import { serverQueries as clientServerQueries } from '@/features/servers/api.ts'
import { cn } from '@/utils'
import type { I18n } from '@lingui/core'
import { msg } from '@lingui/core/macro'
import { Trans, useLingui } from '@lingui/react/macro'
import { useDebouncedValue } from '@mantine/hooks'
import {
    IconBoxMargin,
    IconBroadcast,
    IconChevronLeft,
    IconDownload,
    IconHome,
    IconKey,
    IconLock,
    IconMapPins,
    IconPlus,
    IconSearch,
    IconServer,
    IconUser,
} from '@tabler/icons-react'
import { useQuery } from '@tanstack/react-query'
import { useLocation, useRouter } from '@tanstack/react-router'
import { useMemo, useState } from 'react'

import {
    CommandDialog,
    CommandEmpty,
    CommandGroup,
    CommandInput,
    CommandItem,
    CommandList,
} from '@/components/ui/Command'
import {
    type NavGroup,
    type Route,
    type SidebarNav,
    navText,
} from '@/components/ui/Navigation/Navigation.types.ts'

interface CommandEntry {
    id: string
    icon: Route['icon']
    label: string
    path: string
    detail?: string
    keywords?: string[]
}

interface CommandEntryGroup {
    label: string
    items: CommandEntry[]
}

interface Props {
    nav: SidebarNav
    open: boolean
    onOpenChange: (open: boolean) => void
}

const clientGroups: NavGroup[] = [
    {
        label: msg`Customer`,
        items: [
            {
                icon: IconServer,
                label: msg`Servers`,
                path: '/',
                activeOptions: { exact: true },
            },
        ],
    },
]

const adminGroups: NavGroup[] = [
    {
        label: msg`Admin`,
        items: [
            {
                icon: IconHome,
                label: msg`Dashboard`,
                path: '/admin',
                activeOptions: { exact: true },
            },
            {
                icon: IconServer,
                label: msg`Nodes`,
                path: '/admin/nodes',
            },
            {
                icon: IconBroadcast,
                label: msg`Relays`,
                path: '/admin/relays',
            },
            {
                icon: IconServer,
                label: msg`Servers`,
                path: '/admin/servers',
            },
            {
                icon: IconMapPins,
                label: msg`IPAM`,
                path: '/admin/ipam',
            },
            {
                icon: IconBoxMargin,
                label: msg`Images`,
                path: '/admin/images',
            },
            {
                icon: IconKey,
                label: msg`API tokens`,
                path: '/admin/tokens',
            },
        ],
    },
]

const uniqueItems = (items: Route[]) => {
    const paths = new Set<string>()

    return items.filter(item => {
        if (paths.has(item.path)) {
            return false
        }

        paths.add(item.path)

        return true
    })
}

const uniqueEntries = (items: CommandEntry[]) => {
    const paths = new Set<string>()

    return items.filter(item => {
        if (paths.has(item.path)) {
            return false
        }

        paths.add(item.path)

        return true
    })
}

const routeToEntry = (
    i18n: I18n,
    item: Route,
    prefix: string
): CommandEntry => ({
    id: `${prefix}:${item.path}`,
    icon: item.icon,
    label: i18n._(item.label),
    path: item.path,
    detail: item.path,
})

const NavSearchDialog = ({ nav, open, onOpenChange }: Props) => {
    const { t, i18n } = useLingui()
    const [search, setSearch] = useState('')
    const [debouncedSearch] = useDebouncedValue(search.trim(), 200)
    const router = useRouter()
    const pathname = useLocation({ select: location => location.pathname })
    const { data: user } = useUser()
    const entitySearchEnabled = open && debouncedSearch.length > 0

    const clientServerParams = useMemo(
        () => ({
            perPage: 5,
            filter: debouncedSearch ? { name: debouncedSearch } : undefined,
        }),
        [debouncedSearch]
    )
    const adminServerParams = useMemo(
        () => ({
            page: 1,
            perPage: 5,
            filters: { '*': debouncedSearch },
            sorts: { name: 'asc' as const },
        }),
        [debouncedSearch]
    )
    const nodeParams = useMemo(
        () => ({
            page: 1,
            perPage: 5,
            filters: { '*': debouncedSearch },
            sorts: { display_name: 'asc' as const },
        }),
        [debouncedSearch]
    )

    /*
     * Searching the fleet needs the admin server and node lists, so it is gated on the permission
     * that opens those endpoints rather than on being an unrestricted admin -- a Support role can
     * read both and would otherwise search only its own servers.
     */
    const canSearchFleet =
        user?.adminPermissions?.includes('servers.read') === true
    const canReachAdmin = (user?.adminPermissions?.length ?? 0) > 0

    const clientServers = useQuery({
        ...clientServerQueries.list(clientServerParams),
        enabled: entitySearchEnabled,
    })
    const adminServers = useQuery({
        ...adminServerQueries.list(adminServerParams),
        enabled: entitySearchEnabled && canSearchFleet,
    })
    const nodes = useQuery({
        ...nodeQueries.list(nodeParams),
        enabled:
            entitySearchEnabled &&
            user?.adminPermissions?.includes('nodes.read') === true,
    })

    const groups = useMemo<CommandEntryGroup[]>(() => {
        const currentItems = nav.groups.flatMap(group => group.items)
        const globalGroups = canReachAdmin
            ? [...clientGroups, ...adminGroups]
            : clientGroups
        const currentPaths = new Set(currentItems.map(item => item.path))
        const secondaryGroups = globalGroups
            .map(group => ({
                ...group,
                items: group.items.filter(item => !currentPaths.has(item.path)),
            }))
            .filter(group => group.items.length > 0)

        const parent = nav.back ? i18n._(nav.back.label) : ''

        const routeGroups: CommandEntryGroup[] = [
            ...(currentItems.length > 0
                ? [
                      {
                          label: nav.context
                              ? navText(i18n, nav.context.title)
                              : t`Current view`,
                          items: uniqueItems(currentItems).map(item =>
                              routeToEntry(i18n, item, 'current')
                          ),
                      },
                  ]
                : []),
            ...(nav.back
                ? [
                      {
                          label: t`Context`,
                          items: [
                              {
                                  id: `back:${nav.back.to}`,
                                  icon: IconChevronLeft,
                                  label: t`Back to ${parent}`,
                                  path: nav.back.to,
                                  detail: t`Return to the parent view`,
                                  keywords: ['back', 'parent'],
                              },
                          ],
                      },
                  ]
                : []),
            ...secondaryGroups.map((group, index) => ({
                label: group.label ? i18n._(group.label) : t`Navigation`,
                items: uniqueItems(group.items).map(item =>
                    routeToEntry(i18n, item, `global-${index}`)
                ),
            })),
        ]

        const actionItems: CommandEntry[] = [
            ...(user?.adminPermissions?.includes('servers.manage')
                ? [
                      {
                          id: 'action:create-server',
                          icon: IconPlus,
                          label: t`Create server`,
                          path: '/admin/servers/create',
                          detail: t`Admin action`,
                          keywords: ['add', 'new', 'provision'],
                      },
                      {
                          id: 'action:import-server',
                          icon: IconDownload,
                          label: t`Import server`,
                          path: '/admin/servers/import',
                          detail: t`Admin action`,
                          keywords: ['existing', 'vm', 'guest', 'adopt'],
                      },
                      {
                          id: 'action:create-node',
                          icon: IconPlus,
                          label: t`Create node`,
                          path: '/admin/nodes/create',
                          detail: t`Admin action`,
                          keywords: ['add', 'new', 'infrastructure'],
                      },
                      {
                          id: 'action:switch-admin',
                          icon: IconHome,
                          label: t`Switch to admin console`,
                          path: '/admin',
                          detail: t`Workspace`,
                          keywords: ['workspace', 'console'],
                      },
                  ]
                : []),
            {
                id: 'action:switch-client',
                icon: IconServer,
                label: t`Switch to customer area`,
                path: '/',
                detail: t`Workspace`,
                keywords: ['workspace', 'servers'],
            },
            {
                id: 'action:profile',
                icon: IconUser,
                label: t`Edit your profile`,
                path: '/account',
                detail: t`Account`,
                keywords: [
                    'account',
                    'profile',
                    'name',
                    'email',
                    'avatar',
                    'picture',
                ],
            },
            {
                id: 'action:security',
                icon: IconLock,
                label: t`Manage account security`,
                path: '/account/security',
                detail: t`Account`,
                keywords: ['account', 'passkeys', 'sessions', 'tokens'],
            },
        ].filter(item => item.path !== pathname)

        return [
            ...routeGroups,
            ...(actionItems.length > 0
                ? [{ label: t`Actions`, items: uniqueEntries(actionItems) }]
                : []),
        ].filter(group => group.items.length > 0)
    }, [
        canReachAdmin,
        nav.back,
        nav.context?.title,
        nav.groups,
        pathname,
        user?.adminPermissions,
        i18n,
        t,
    ])

    const entityGroups = useMemo<CommandEntryGroup[]>(() => {
        if (!entitySearchEnabled) {
            return []
        }

        const result: CommandEntryGroup[] = []

        if (clientServers.data?.items.length) {
            result.push({
                label: t`My servers`,
                items: clientServers.data.items.map(server => ({
                    id: `client-server:${server.uuid}`,
                    icon: IconServer,
                    label: server.name,
                    path: `/servers/${server.uuid}`,
                    detail: server.hostname,
                    keywords: [
                        server.hostname,
                        server.uuid,
                        server.uuidShort,
                        server.lifecycle,
                    ],
                })),
            })
        }

        if (adminServers.data?.items.length) {
            result.push({
                label: t`Admin servers`,
                items: adminServers.data.items.map(server => ({
                    id: `admin-server:${server.id}`,
                    icon: IconServer,
                    label: server.name,
                    path: `/admin/servers/${server.id}`,
                    detail: server.hostname,
                    keywords: [
                        server.hostname,
                        server.uuid,
                        server.uuidShort,
                        server.lifecycle,
                    ],
                })),
            })
        }

        if (nodes.data?.items.length) {
            result.push({
                label: t`Nodes`,
                items: nodes.data.items.map(node => ({
                    id: `node:${node.id}`,
                    icon: IconServer,
                    label: node.displayName,
                    path: `/admin/nodes/${node.id}`,
                    detail: node.fqdn,
                    keywords: [node.name, node.fqdn, String(node.id)],
                })),
            })
        }

        return result
    }, [
        adminServers.data?.items,
        clientServers.data?.items,
        entitySearchEnabled,
        nodes.data?.items,
        t,
    ])

    const isSearchingEntities =
        entitySearchEnabled &&
        (clientServers.isFetching ||
            (canSearchFleet && (adminServers.isFetching || nodes.isFetching)))

    const selectItem = (item: CommandEntry) => {
        onOpenChange(false)
        setSearch('')
        void router.navigate({ to: item.path })
    }

    const handleOpenChange = (value: boolean) => {
        onOpenChange(value)

        if (!value) {
            setSearch('')
        }
    }

    return (
        <CommandDialog open={open} onOpenChange={handleOpenChange}>
            <CommandInput
                value={search}
                onValueChange={setSearch}
                placeholder={t`Search pages, servers and nodes`}
                trailing={
                    <kbd className='text-meta text-muted-foreground ring-edge/70 rounded-[5px] px-1.5 py-px font-sans ring-1 max-sm:hidden'>
                        esc
                    </kbd>
                }
            />
            <CommandList className='max-h-[min(420px,60dvh)]'>
                <CommandEmpty>
                    <Trans>No results</Trans>
                </CommandEmpty>
                {[...entityGroups, ...groups].map((group, index) => (
                    <CommandGroup
                        key={`${index}-${group.label}`}
                        heading={group.label}
                    >
                        {group.items.map(item => (
                            <CommandItem
                                key={item.id}
                                value={`${item.label} ${item.path} ${item.detail ?? ''}`}
                                keywords={item.keywords}
                                onSelect={() => selectItem(item)}
                            >
                                <EntryTile icon={item.icon} />
                                <span className='min-w-0 flex-1 truncate font-medium'>
                                    {item.label}
                                </span>
                                {item.detail ? (
                                    <span
                                        className={cn(
                                            'text-meta text-muted-foreground ml-auto truncate tabular-nums',
                                            item.detail.length > 24
                                                ? 'max-w-48'
                                                : null
                                        )}
                                    >
                                        {item.detail}
                                    </span>
                                ) : null}
                            </CommandItem>
                        ))}
                    </CommandGroup>
                ))}
                {isSearchingEntities ? (
                    <CommandGroup heading={t`Search`}>
                        <CommandItem disabled value='searching entities'>
                            <EntryTile icon={IconSearch} />
                            <span className='text-muted-foreground'>
                                <Trans>Searching…</Trans>
                            </span>
                        </CommandItem>
                    </CommandGroup>
                ) : null}
            </CommandList>
        </CommandDialog>
    )
}

// The 24px tile each row leads with (Frost board's command bar).
const EntryTile = ({ icon: Icon }: { icon: Route['icon'] }) => (
    <span
        aria-hidden
        className='bg-hover text-muted-foreground rounded-tile flex size-6 shrink-0 items-center justify-center'
    >
        <Icon className='size-3.5' stroke={2} />
    </span>
)

export default NavSearchDialog
