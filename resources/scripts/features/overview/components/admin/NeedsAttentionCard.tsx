import { type UpdateStatus, useUpdateStatus } from '@/features/updates/api.ts'
import { cn } from '@/utils'
import { isolate } from '@/utils/bidi.ts'
import { plural, t } from '@lingui/core/macro'
import { Trans } from '@lingui/react/macro'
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

import { bytes, num } from './overview-helpers'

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

/** Names the nodes and the relays, leaving out whichever is none. */
const retiredKeyTitle = (nodes: number, relays: number): string => {
    if (relays === 0) {
        return plural(nodes, {
            one: '# node on a retired panel key',
            other: '# nodes on a retired panel key',
        })
    }

    if (nodes === 0) {
        return plural(relays, {
            one: '# relay on a retired panel key',
            other: '# relays on a retired panel key',
        })
    }

    return t`${plural(nodes, { one: '# node', other: '# nodes' })} and ${plural(relays, { one: '# relay', other: '# relays' })} on a retired panel key`
}

/** Names the nodes and the relays, leaving out whichever is none. */
const unverifiedDetail = (nodes: number, relays: number): string => {
    if (relays === 0) {
        return plural(nodes, {
            one: 'Anchor on # node accepts it because the panel key vouches for it.',
            other: 'Anchor on # nodes accepts it because the panel key vouches for it.',
        })
    }

    if (nodes === 0) {
        return plural(relays, {
            one: 'Anchor on # relay accepts it because the panel key vouches for it.',
            other: 'Anchor on # relays accepts it because the panel key vouches for it.',
        })
    }

    return t`Anchor on ${plural(nodes, { one: '# node', other: '# nodes' })} and ${plural(relays, { one: '# relay', other: '# relays' })} accepts it because the panel key vouches for it.`
}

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
            name: isolate(node.displayName),
            node: true,
            tlsMode: node.panelTlsMode,
            keyStatus: node.panelKeyStatus,
            link: nodeLink(node.id),
        })),
        ...relays.map(relay => ({
            id: `relay-${relay.id}`,
            name: isolate(relay.name),
            node: false,
            tlsMode: relay.panelTlsMode,
            keyStatus: relay.panelKeyStatus,
            link: { to: '/admin/relays' } as LinkProps,
        })),
    ]

    const count = (list: typeof installs): [nodes: number, relays: number] => [
        list.filter(item => item.node).length,
        list.filter(item => !item.node).length,
    ]

    const retired = installs.filter(item => item.keyStatus === 'retired')
    if (retired.length > 0) {
        items.push({
            id: 'panel-key-retired',
            tone: 'danger',
            icon: IconKey,
            title: retiredKeyTitle(...count(retired)),
            detail: t`Anchor refuses the panel’s replies until the new key is pinned.`,
            action: {
                label: t`Review`,
                link: { to: '/admin/settings/anchor' },
            },
        })
    }

    installs
        .filter(item => item.tlsMode === 'off' || item.tlsMode === 'plain')
        .forEach(item => {
            const { name } = item

            items.push({
                id: `panel-tls-${item.id}`,
                tone: 'danger',
                icon: IconLockOpen,
                title:
                    item.tlsMode === 'off'
                        ? t`Anchor on ${name} doesn’t verify the panel’s certificate`
                        : t`Anchor on ${name} connects to the panel over HTTP`,
                detail: t`Its enrollment token and secret can be read on the network.`,
                action: { label: t`Review`, link: item.link },
            })
        })

    const pinned = installs.filter(item => item.tlsMode === 'pinned')
    if (pinned.length > 0) {
        items.push({
            id: 'panel-tls-pinned',
            tone: 'warning',
            icon: IconShieldOff,
            title: t`Panel certificate not CA-verified`,
            detail: unverifiedDetail(...count(pinned)),
            action: {
                label: t`Review`,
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
    const { failedServers, flaggedClusters } = summary
    const flaggedServers = servers.flagged
    const failedBackups = backups.failed
    const items: AttentionItem[] = []

    if (failedServers > 0) {
        items.push({
            id: 'failed-servers',
            tone: 'danger',
            icon: IconAlertTriangle,
            title: plural(failedServers, {
                one: '# server with a failed operation',
                other: '# servers with a failed operation',
            }),
            detail: t`An install, migration or deletion that didn't finish.`,
            action: { label: t`Review`, link: serversWith('failed') },
        })
    }

    if (flaggedClusters > 0) {
        items.push({
            id: 'flagged-clusters',
            tone: 'danger',
            icon: IconNetwork,
            title: plural(flaggedClusters, {
                one: '# cluster identity flagged',
                other: '# cluster identities flagged',
            }),
            detail: t`Members don't match the ones Convoy recorded.`,
            action: { label: t`Review`, link: { to: '/admin/nodes' } },
        })
    }

    if (flaggedServers > 0) {
        items.push({
            id: 'flagged-servers',
            tone: 'danger',
            icon: IconAlertTriangle,
            title: plural(flaggedServers, {
                one: '# server flagged',
                other: '# servers flagged',
            }),
            detail: t`Placement couldn't be reconciled automatically.`,
            action: { label: t`Review`, link: serversWith('flagged') },
        })
    }

    if (failedBackups > 0) {
        items.push({
            id: 'failed-backups',
            tone: 'danger',
            icon: IconArchive,
            title: plural(failedBackups, {
                one: '# backup failed',
                other: '# backups failed',
            }),
            detail: t`Backups that didn't complete.`,
            action: { label: t`View`, link: { to: '/admin/policies/backups' } },
        })
    }

    items.push(...panelLinkItems(data))

    nodes
        .filter(node => node.firewallEnforced === false)
        .forEach(node => {
            const name = isolate(node.displayName)

            items.push({
                id: `node-firewall-${node.id}`,
                tone: 'warning',
                icon: IconShieldOff,
                title: t`Firewall not enforced on ${name}`,
                detail: t`Server firewall rules don't apply until you turn it on.`,
                action: {
                    label: t`Review`,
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
            const name = isolate(node.displayName)
            const percent = Math.round(node.memory.percent)
            const total = bytes(node.memory.total)

            items.push({
                id: `node-capacity-${node.id}`,
                tone: 'warning',
                icon: IconServer2,
                title: t`${name} near memory capacity`,
                detail: t`Allocated ${percent}% of ${total}.`,
                action: {
                    label: t`View`,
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

const updateItem = (update: UpdateStatus): AttentionItem => {
    const latestVersion = update.latestVersion ?? ''
    const { currentVersion } = update

    return {
        id: 'update-available',
        tone: 'info',
        icon: IconArrowUp,
        title: t`Convoy ${latestVersion} is available`,
        detail: t`This panel is running ${currentVersion}.`,
        action: { label: t`View`, link: { to: '/admin/settings/updates' } },
    }
}

/** What a fresh install (no servers yet) still has to set up. */
const deriveSetup = (
    data: OverviewData,
    update: UpdateStatus | undefined
): AttentionItem[] => {
    const { nodes } = data.summary

    return [
        {
            id: 'setup-node',
            tone: 'info',
            icon: IconServer2,
            title: nodes > 0 ? t`Add another node` : t`Add a node`,
            detail: plural(nodes, {
                one: '# node enrolled.',
                other: '# nodes enrolled.',
            }),
            action: { label: t`Add node`, link: { to: '/admin/nodes/create' } },
        },
        ...(data.addresses.pools === 0
            ? [
                  {
                      id: 'setup-ip',
                      tone: 'info',
                      icon: IconNetwork,
                      title: t`Create an IP pool`,
                      action: { label: t`View`, link: { to: '/admin/ipam' } },
                  } satisfies AttentionItem,
              ]
            : []),
        ...(data.isos.total === 0
            ? [
                  {
                      id: 'setup-iso',
                      tone: 'info',
                      icon: IconDisc,
                      title: t`Upload an ISO`,
                      action: { label: t`View`, link: { to: '/admin/isos' } },
                  } satisfies AttentionItem,
              ]
            : []),
        {
            id: 'setup-team',
            tone: 'info',
            icon: IconUserPlus,
            title: t`Invite your team`,
            action: { label: t`View`, link: { to: '/admin/users' } },
        },
        ...(update?.updateAvailable ? [updateItem(update)] : []),
    ]
}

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
    const title = isFresh ? t`Finish setup` : t`Needs attention`
    const visible = items.slice(0, MAX_VISIBLE)
    const shown = num(MAX_VISIBLE)
    const total = num(items.length)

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
                        title={t`All clear`}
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
                        <Trans>
                            {shown} of {total}
                        </Trans>
                    </span>
                    <Button
                        variant={'outline'}
                        onClick={() => setShowAll(true)}
                    >
                        <Trans>Show all</Trans>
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
