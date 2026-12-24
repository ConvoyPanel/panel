import { useUser } from '@/features/auth/api.ts'
import { openPages, usePageAccess } from '@/features/auth/page-access.ts'
import useSignOut from '@/features/auth/use-sign-out.ts'
import { consoleLink } from '@/features/servers/components/client/Overview/ConsolePicker.tsx'
import useConsoleType from '@/features/servers/console/use-console-type.ts'
import { useServer } from '@/features/servers/detail/api.ts'
import { holdsPermission } from '@/features/users/reach.ts'
import { useTheme } from '@/providers/theme-provider.tsx'
import { clientNav } from '@/routes/_app/_dashboard.tsx'
import { adminNav } from '@/routes/_app/admin/_dashboard.tsx'
import { settingsNav } from '@/routes/_app/admin/settings.tsx'
import { cn } from '@/utils'
import { Trans, useLingui } from '@lingui/react/macro'
import {
    IconDeviceDesktop,
    IconDownload,
    IconLogout,
    IconMoon,
    IconPlus,
    IconSearch,
    IconSun,
    IconTerminal2,
} from '@tabler/icons-react'
import { useRouter } from '@tanstack/react-router'
import { useState } from 'react'

import {
    CommandDialog,
    CommandEmpty,
    CommandGroup,
    CommandInput,
    CommandItem,
    CommandList,
} from '@/components/ui/Command'
import {
    type Route,
    type SidebarNav,
    flattenNav,
    navText,
} from '@/components/ui/Navigation/Navigation.types.ts'
import matchEntries, {
    type Searchable,
    matchScore,
} from '@/components/ui/Navigation/match-entries.ts'
import pageKeywords from '@/components/ui/Navigation/page-keywords.ts'
import useEntitySearch from '@/components/ui/Navigation/use-entity-search.ts'

/** A row, which opens a page or does something. */
export type CommandEntry = Searchable & {
    id: string
    icon: Route['icon']
} & ({ to: string; search?: Record<string, string> } | { run: () => void })

export interface CommandEntryGroup {
    label: string
    items: CommandEntry[]
}

interface Props {
    nav: SidebarNav
    open: boolean
    onOpenChange: (open: boolean) => void
}

const SERVER_PATH = /^\/servers\/([^/]+)$/

/** The pages this account can open, starting with the ones around this one. */
const usePages = (nav: SidebarNav): CommandEntryGroup[] => {
    const { t, i18n } = useLingui()
    const { data: user } = useUser()
    const canOpen = usePageAccess()
    const isStaff = (user?.adminPermissions.length ?? 0) > 0

    const groups: [label: string, nav: SidebarNav][] = [
        ...(isStaff
            ? ([
                  [t`Admin`, openPages(adminNav, canOpen)],
                  [t`Settings`, openPages(settingsNav, canOpen)],
              ] as [string, SidebarNav][])
            : []),
        [isStaff ? t`Customer area` : t`Pages`, clientNav],
    ]

    // A server's, a node's or a user's own pages, which no other nav has.
    if (nav.context && nav.key !== settingsNav.key) {
        groups.unshift([navText(i18n, nav.context.title), nav])
    } else {
        // The section on screen comes first; the rest keep their order.
        groups.sort(
            ([, a], [, b]) => +(b.key === nav.key) - +(a.key === nav.key)
        )
    }

    const seen = new Set<string>()

    return groups.map(([label, { groups }]) => ({
        label,
        items: flattenNav({ key: '', groups })
            .filter(({ path }) => !seen.has(path) && seen.add(path))
            .map(({ icon, label, path }) => ({
                id: `page:${path}`,
                icon,
                label: i18n._(label),
                keywords: pageKeywords(i18n, path),
                to: path,
            })),
    }))
}

/** Things to do from anywhere. Power stays on the server's own page, which asks first. */
const useActions = (nav: SidebarNav, open: boolean): CommandEntryGroup => {
    const { t } = useLingui()
    const { data: user } = useUser()
    const { theme, setTheme } = useTheme()
    const signOut = useSignOut()
    const router = useRouter()
    const [consoleType, rememberConsoleType] = useConsoleType()
    const can = (permission: App.Enums.Admin.AdminPermission) =>
        holdsPermission(user?.adminPermissions ?? [], permission)

    // A server's admin pages link to its own pages too.
    const uuid = flattenNav(nav)
        .map(({ path }) => SERVER_PATH.exec(path)?.[1])
        .find(Boolean)
    const { data: server } = useServer(uuid ?? '', {
        enabled: open && uuid !== undefined,
    })

    const themes = [
        {
            theme: 'light' as const,
            icon: IconSun,
            label: t`Use the light theme`,
        },
        {
            theme: 'dark' as const,
            icon: IconMoon,
            label: t`Use the dark theme`,
        },
        {
            theme: 'system' as const,
            icon: IconDeviceDesktop,
            label: t`Use the system theme`,
        },
    ]

    return {
        label: t`Actions`,
        items: [
            ...(server?.permissions.includes('console.session')
                ? [
                      {
                          id: 'action:console',
                          icon: IconTerminal2,
                          label: t`Open console`,
                          detail: server.name,
                          keywords: t({
                              message: 'terminal, vnc, serial, screen',
                              comment: 'Search words for opening a console',
                          }),
                          run: () => {
                              const type = consoleType ?? 'novnc'
                              rememberConsoleType(type)
                              void router.navigate(
                                  consoleLink(server.uuid, type)
                              )
                          },
                      },
                  ]
                : []),
            ...(can('servers.manage')
                ? [
                      {
                          id: 'action:new-server',
                          icon: IconPlus,
                          label: t`New server`,
                          keywords: t({
                              message: 'create, add, vps, vm, deploy',
                              comment: 'Search words for creating a server',
                          }),
                          to: '/admin/servers/create',
                      },
                      {
                          id: 'action:import-server',
                          icon: IconDownload,
                          label: t`Import server`,
                          keywords: t({
                              message: 'existing, vm, guest, adopt',
                              comment: 'Search words for importing a VM',
                          }),
                          to: '/admin/servers/import',
                      },
                  ]
                : []),
            ...(can('anchors.manage')
                ? [
                      {
                          id: 'action:new-node',
                          icon: IconPlus,
                          label: t`Add node`,
                          keywords: t({
                              message: 'new, create, enroll, proxmox, host',
                              comment: 'Search words for adding a node',
                          }),
                          to: '/admin/nodes/create',
                      },
                  ]
                : []),
            ...themes
                .filter(option => option.theme !== theme)
                .map(option => ({
                    id: `action:theme-${option.theme}`,
                    icon: option.icon,
                    label: option.label,
                    keywords: t({
                        message: 'theme, mode, appearance, colors',
                        comment: 'Search words for changing the theme',
                    }),
                    run: () => setTheme(option.theme),
                })),
            {
                id: 'action:sign-out',
                icon: IconLogout,
                label: t`Sign out`,
                keywords: t({
                    message: 'log out, logout, log off, exit',
                    comment: 'Search words for signing out',
                }),
                run: () => void signOut(),
            },
        ],
    }
}

/**
 * The pages and actions a search is for, the group with the best match first.
 * They go before what the API finds: they're here at once, so the highlighted
 * row stays where it is when the rest arrives.
 */
const bestGroupsFirst = (groups: CommandEntryGroup[], search: string) => {
    const best = ({ items }: CommandEntryGroup) =>
        (items[0] && matchScore(items[0], search)) ?? Infinity

    return groups
        .map(group => ({ ...group, items: matchEntries(group.items, search) }))
        .sort((a, b) => best(a) - best(b))
}

const NavSearchDialog = ({ nav, open, onOpenChange }: Props) => {
    const { t } = useLingui()
    const [search, setSearch] = useState('')
    const router = useRouter()
    const { data: user } = useUser()
    const isStaff = (user?.adminPermissions?.length ?? 0) > 0

    const pages = usePages(nav)
    const actions = useActions(nav, open)
    const entities = useEntitySearch({ open, search, isStaff })

    const fixed = [...pages, actions]
    const groups = (
        search.trim()
            ? [...bestGroupsFirst(fixed, search), ...entities.groups]
            : [...entities.groups, ...fixed]
    ).filter(({ items }) => items.length > 0)

    const handleOpenChange = (value: boolean) => {
        onOpenChange(value)

        if (!value) {
            setSearch('')
        }
    }

    const selectItem = (item: CommandEntry) => {
        handleOpenChange(false)

        if ('run' in item) {
            item.run()
        } else {
            void router.navigate({ to: item.to, search: item.search })
        }
    }

    return (
        <CommandDialog
            open={open}
            onOpenChange={handleOpenChange}
            shouldFilter={false}
        >
            <CommandInput
                value={search}
                onValueChange={setSearch}
                placeholder={
                    isStaff
                        ? t`Search pages, servers, users and addresses`
                        : t`Search pages and servers`
                }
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
                {groups.map(group => (
                    <CommandGroup key={group.label} heading={group.label}>
                        {group.items.map(item => (
                            <CommandItem
                                key={item.id}
                                value={item.id}
                                onSelect={() => selectItem(item)}
                            >
                                <EntryTile icon={item.icon} />
                                <span className='min-w-0 flex-1 truncate font-medium'>
                                    <bdi>{item.label}</bdi>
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
                                        <bdi>{item.detail}</bdi>
                                    </span>
                                ) : null}
                            </CommandItem>
                        ))}
                    </CommandGroup>
                ))}
                {entities.isSearching ? (
                    <CommandGroup heading={t`Search`}>
                        <CommandItem disabled value='searching'>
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
