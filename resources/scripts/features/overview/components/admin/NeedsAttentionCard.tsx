import { type UpdateStatus, useUpdateStatus } from '@/features/updates/api.ts'
import { cn } from '@/utils'
import { isolate } from '@/utils/bidi.ts'
import {
    IconAlertTriangle,
    IconArchive,
    IconArrowUp,
    IconCheck,
    IconDisc,
    IconKey,
    IconLockOpen,
    IconNetwork,
    IconServer2,
    IconShieldOff,
    IconUserPlus,
} from '@tabler/icons-react'
import { Link, type LinkProps } from '@tanstack/react-router'
import { useState } from 'react'

import { TablerIcon } from '@/lib/tabler.ts'

import { Button } from '@/components/ui/Button'
import {
    Card,
    CardAction,
    CardContent,
    CardFooter,
    CardHeader,
    CardTitle,
} from '@/components/ui/Card'
import { SimpleEmptyState } from '@/components/ui/EmptyStates'
import {
    Sheet,
    SheetContent,
    SheetHeader,
    SheetTitle,
} from '@/components/ui/Sheet'

import { bytes, num, plural } from './overview-helpers'

type OverviewData = App.Data.Admin.Overview.OverviewData

/** Rows shown in the card; the rest open in a sheet, so the card never grows. */
const MAX_VISIBLE = 4

/** The icon tile's tint: a failure, a capacity warning, or news. */
type ItemTone = 'danger' | 'warning' | 'info'

interface AttentionItem {
    id: string
    tone: ItemTone
    icon: TablerIcon
    /** A name in it goes through `isolate()`. */
    title: string
    /** One line of fact under the title. */
    detail?: string
    action: { label: string; link: LinkProps }
}

const toneClass: Record<ItemTone, string> = {
    danger: 'bg-danger-tint text-danger-text',
    warning: 'bg-warning-tint text-warning-text',
    info: 'bg-info-tint text-info-text',
}

/**
 * A tinted icon tile, the title and one line, and a 28px outline action
 * (Dashboard board): 10px round the row, 12px on the left so the tile lines
 * up with the tray's title.
 */
const AttentionRow = ({ item }: { item: AttentionItem }) => {
    const Icon = item.icon

    return (
        <li className={'flex min-w-0 items-center gap-3 py-2.5 pr-2.5 pl-3'}>
            <span
                aria-hidden
                className={cn(
                    'grid size-7 shrink-0 place-items-center rounded-[7px]',
                    toneClass[item.tone]
                )}
            >
                <Icon className={'size-[15px]'} stroke={2} />
            </span>
            <span className={'flex min-w-0 flex-1 flex-col'}>
                <span className={'text-foreground truncate font-medium'}>
                    {item.title}
                </span>
                {item.detail && (
                    <span
                        className={'text-hint text-muted-foreground truncate'}
                    >
                        {item.detail}
                    </span>
                )}
            </span>
            <Button asChild variant={'outline'} size={'sm'}>
                <Link {...item.action.link}>{item.action.label}</Link>
            </Button>
        </li>
    )
}

const serversWith = (status: 'failed' | 'flagged') =>
    ({ to: '/admin/servers', search: { status } }) as LinkProps

const nodeLink = (id: number) =>
    ({
        to: '/admin/nodes/$nodeId',
        params: { nodeId: String(id) },
    }) as LinkProps

/** "3 nodes and 1 relay", leaving out whichever is none. */
const installations = (nodes: number, relays: number): string =>
    [
        nodes > 0 ? plural(nodes, 'node') : null,
        relays > 0 ? plural(relays, 'relay') : null,
    ]
        .filter(Boolean)
        .join(' and ')

/**
 * How Anchor on each node and relay trusts the panel. A certificate no CA
 * vouches for is one entry for all of them: on an install on an IP address
 * every node has it. Verification off and plain HTTP are one entry each, and
 * so is a node or relay on a retired panel key, grouped.
 */
const panelLinkItems = (data: OverviewData): AttentionItem[] => {
    const items: AttentionItem[] = []
    // The bundled relay reaches the panel inside the stack, over HTTP on purpose.
    const relays = data.relays.filter(
        relay => !(relay.bundled && relay.panelTlsMode === 'plain')
    )
    const installs = [
        ...data.nodes.map(node => ({
            id: `node-${node.id}`,
            name: node.displayName,
            node: true,
            tlsMode: node.panelTlsMode,
            keyStatus: node.panelKeyStatus,
            link: nodeLink(node.id),
        })),
        ...relays.map(relay => ({
            id: `relay-${relay.id}`,
            name: relay.name,
            node: false,
            tlsMode: relay.panelTlsMode,
            keyStatus: relay.panelKeyStatus,
            link: { to: '/admin/relays' } as LinkProps,
        })),
    ]

    const count = (list: typeof installs) =>
        installations(
            list.filter(item => item.node).length,
            list.filter(item => !item.node).length
        )

    const retired = installs.filter(item => item.keyStatus === 'retired')
    if (retired.length > 0) {
        items.push({
            id: 'panel-key-retired',
            tone: 'danger',
            icon: IconKey,
            title: `${count(retired)} on a retired panel key`,
            detail: 'Anchor refuses the panel’s replies until the new key is pinned.',
            action: {
                label: 'Review',
                link: { to: '/admin/settings/anchor' },
            },
        })
    }

    installs
        .filter(item => item.tlsMode === 'off' || item.tlsMode === 'plain')
        .forEach(item => {
            items.push({
                id: `panel-tls-${item.id}`,
                tone: 'danger',
                icon: IconLockOpen,
                title:
                    item.tlsMode === 'off'
                        ? `Anchor on ${item.name} doesn’t verify the panel’s certificate`
                        : `Anchor on ${item.name} connects to the panel over HTTP`,
                detail: 'Its enrollment token and secret can be read on the network.',
                action: { label: 'Review', link: item.link },
            })
        })

    const pinned = installs.filter(item => item.tlsMode === 'pinned')
    if (pinned.length > 0) {
        items.push({
            id: 'panel-tls-pinned',
            tone: 'warning',
            icon: IconShieldOff,
            title: 'Panel certificate not CA-verified',
            detail: `Anchor on ${count(pinned)} accepts it because the panel key vouches for it.`,
            action: {
                label: 'Review',
                link: { to: '/admin/settings/anchor' },
            },
        })
    }

    return items
}

/** Real problems worth surfacing, most severe first. Empty when all is well. */
const deriveAttention = (
    data: OverviewData,
    update: UpdateStatus | undefined
): AttentionItem[] => {
    const { summary, servers, backups, nodes } = data
    const items: AttentionItem[] = []

    if (summary.failedServers > 0) {
        items.push({
            id: 'failed-servers',
            tone: 'danger',
            icon: IconAlertTriangle,
            title: `${plural(summary.failedServers, 'server')} with a failed operation`,
            detail: "An install, migration or deletion that didn't finish.",
            action: { label: 'Review', link: serversWith('failed') },
        })
    }

    if (summary.flaggedClusters > 0) {
        items.push({
            id: 'flagged-clusters',
            tone: 'danger',
            icon: IconNetwork,
            title: `${plural(summary.flaggedClusters, 'cluster identity', 'cluster identities')} flagged`,
            detail: "Members don't match the ones Convoy recorded.",
            action: { label: 'Review', link: { to: '/admin/nodes' } },
        })
    }

    if (servers.flagged > 0) {
        items.push({
            id: 'flagged-servers',
            tone: 'danger',
            icon: IconAlertTriangle,
            title: `${plural(servers.flagged, 'server')} flagged`,
            detail: "Placement couldn't be reconciled automatically.",
            action: { label: 'Review', link: serversWith('flagged') },
        })
    }

    if (backups.failed > 0) {
        items.push({
            id: 'failed-backups',
            tone: 'danger',
            icon: IconArchive,
            title: `${plural(backups.failed, 'backup')} failed`,
            detail: "Backups that didn't complete.",
            action: { label: 'View', link: { to: '/admin/policies/backups' } },
        })
    }

    items.push(...panelLinkItems(data))

    nodes
        .filter(node => node.firewallEnforced === false)
        .forEach(node => {
            items.push({
                id: `node-firewall-${node.id}`,
                tone: 'warning',
                icon: IconShieldOff,
                title: `Firewall not enforced on ${isolate(node.displayName)}`,
                detail: "Server firewall rules don't apply until you turn it on.",
                action: {
                    label: 'Review',
                    link: {
                        to: '/admin/nodes/$nodeId',
                        params: { nodeId: String(node.id) },
                    } as LinkProps,
                },
            })
        })

    nodes
        .filter(node => node.memory.percent >= 90)
        .forEach(node => {
            items.push({
                id: `node-capacity-${node.id}`,
                tone: 'warning',
                icon: IconServer2,
                title: `${isolate(node.displayName)} near memory capacity`,
                detail: `Allocated ${Math.round(node.memory.percent)}% of ${bytes(node.memory.total)}.`,
                action: {
                    label: 'View',
                    link: {
                        to: '/admin/nodes/$nodeId',
                        params: { nodeId: String(node.id) },
                    } as LinkProps,
                },
            })
        })

    // Last: a release behind is worth knowing about, but nothing is broken.
    // This row is the dashboard's only update notice; there is no banner.
    if (update?.updateAvailable) {
        items.push(updateItem(update))
    }

    // Suspension is deliberate, not a fault, so it stays out of this list.
    // The lifecycle card counts it.
    return items
}

const updateItem = (update: UpdateStatus): AttentionItem => ({
    id: 'update-available',
    tone: 'info',
    icon: IconArrowUp,
    title: `Convoy ${update.latestVersion} is available`,
    detail: `This panel is running ${update.currentVersion}.`,
    action: { label: 'View', link: { to: '/admin/settings/updates' } },
})

/** What a fresh install (no servers yet) still has to set up. */
const deriveSetup = (
    data: OverviewData,
    update: UpdateStatus | undefined
): AttentionItem[] => [
    {
        id: 'setup-node',
        tone: 'info',
        icon: IconServer2,
        title: data.summary.nodes > 0 ? 'Add another node' : 'Add a node',
        detail: `${plural(data.summary.nodes, 'node')} enrolled.`,
        action: { label: 'Add node', link: { to: '/admin/nodes/create' } },
    },
    ...(data.addresses.pools === 0
        ? [
              {
                  id: 'setup-ip',
                  tone: 'info',
                  icon: IconNetwork,
                  title: 'Create an IP pool',
                  action: { label: 'View', link: { to: '/admin/ipam' } },
              } satisfies AttentionItem,
          ]
        : []),
    ...(data.isos.total === 0
        ? [
              {
                  id: 'setup-iso',
                  tone: 'info',
                  icon: IconDisc,
                  title: 'Upload an ISO',
                  action: { label: 'View', link: { to: '/admin/isos' } },
              } satisfies AttentionItem,
          ]
        : []),
    {
        id: 'setup-team',
        tone: 'info',
        icon: IconUserPlus,
        title: 'Invite your team',
        action: { label: 'View', link: { to: '/admin/users' } },
    },
    ...(update?.updateAvailable ? [updateItem(update)] : []),
]

interface Props {
    data: OverviewData
    /** A fresh install gets its setup steps instead of alerts. */
    isFresh: boolean
}

const NeedsAttentionCard = ({ data, isFresh }: Props) => {
    const { data: update } = useUpdateStatus()
    const [showAll, setShowAll] = useState(false)

    const items = isFresh
        ? deriveSetup(data, update)
        : deriveAttention(data, update)
    const title = isFresh ? 'Finish setup' : 'Needs attention'
    const visible = items.slice(0, MAX_VISIBLE)

    return (
        <Card>
            <CardHeader>
                <CardTitle>{title}</CardTitle>
                {items.length > 0 && (
                    <CardAction>{num(items.length)}</CardAction>
                )}
            </CardHeader>
            {items.length === 0 ? (
                <CardContent className={'flex flex-col justify-center'}>
                    <SimpleEmptyState
                        illustration={'none'}
                        icon={IconCheck}
                        title={'All clear'}
                    />
                </CardContent>
            ) : (
                <CardContent variant={'rows'} as={'ul'}>
                    {visible.map(item => (
                        <AttentionRow key={item.id} item={item} />
                    ))}
                </CardContent>
            )}
            {items.length > MAX_VISIBLE && (
                <CardFooter>
                    <span>
                        {num(MAX_VISIBLE)} of {num(items.length)}
                    </span>
                    <Button
                        variant={'outline'}
                        onClick={() => setShowAll(true)}
                    >
                        Show all
                    </Button>
                </CardFooter>
            )}

            <Sheet open={showAll} onOpenChange={setShowAll}>
                <SheetContent
                    side={'right'}
                    className={'flex w-full flex-col sm:max-w-md'}
                >
                    <SheetHeader>
                        <SheetTitle>{title}</SheetTitle>
                    </SheetHeader>
                    <div
                        className={
                            'min-h-0 flex-1 overflow-y-auto overscroll-contain'
                        }
                    >
                        <Card>
                            <CardContent variant={'rows'} as={'ul'}>
                                {items.map(item => (
                                    <AttentionRow key={item.id} item={item} />
                                ))}
                            </CardContent>
                        </Card>
                    </div>
                </SheetContent>
            </Sheet>
        </Card>
    )
}

export default NeedsAttentionCard
