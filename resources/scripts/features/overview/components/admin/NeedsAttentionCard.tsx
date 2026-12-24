import { describeServerFlag } from '@/features/servers/flag-copy.ts'
import {
    type UpdateNotice,
    useDismissUpdateNotice,
    useUpdateNotices,
} from '@/features/updates/api.ts'
import useRowTransition from '@/hooks/use-row-transition.ts'
import { isolate } from '@/utils/bidi.ts'
import { i18n } from '@lingui/core'
import { plural, t } from '@lingui/core/macro'
import { Trans } from '@lingui/react/macro'
import {
    IconAlertTriangle,
    IconArchive,
    IconArrowUp,
    IconCheck,
    IconClockPause,
    IconDisc,
    IconKey,
    IconLockOpen,
    IconNetwork,
    IconPlugConnectedX,
    IconServer2,
    IconShieldOff,
    IconUserPlus,
} from '@tabler/icons-react'
import type { LinkProps } from '@tanstack/react-router'
import { useRef, useState } from 'react'

import { formatSince } from '@/lib/dates.ts'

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
import Skeleton from '@/components/ui/Skeleton.tsx'

import AttentionRow, { type AttentionItem } from './AttentionRow'
import { bytes, num } from './overview-helpers'

type OverviewData = App.Data.Admin.Overview.OverviewData
type ServerReference = App.Data.Admin.Overview.ServerReferenceData

/** Rows shown in the card; the rest open in a sheet, so the card never grows. */
const MAX_VISIBLE = 4

/** Nodes a notice names. */
const MAX_NAMES = 3

/** Nodes that are down get a row each, up to this many. */
const MAX_OUTAGES = 3

type Action = NonNullable<AttentionItem['action']>

/** The one server a notice is about, or the list of them. */
const openServers = (
    status: 'failed' | 'flagged',
    only: ServerReference | null
): Action => ({
    label: t`Review`,
    permission: 'servers.read',
    link: only
        ? {
              to: '/admin/servers/$serverId',
              params: { serverId: String(only.id) },
          }
        : ({ to: '/admin/servers', search: { status } } as LinkProps),
})

const nodeLink = (id: number): LinkProps => ({
    to: '/admin/nodes/$nodeId',
    params: { nodeId: String(id) },
})

const openNode = (id: number, label: string): Action => ({
    label,
    permission: 'nodes.read',
    link: nodeLink(id),
})

/** "eu-central-1, us-east-2, us-west-1, and 4 more", in the reader's language. */
const listNodes = (nodes: { displayName: string }[]) => {
    const names = nodes
        .slice(0, MAX_NAMES)
        .map(node => isolate(node.displayName))
    const rest = nodes.length - names.length

    return new Intl.ListFormat(i18n.locale).format(
        rest > 0
            ? [...names, plural(rest, { one: '# more', other: '# more' })]
            : names
    )
}

const serverCount = (count: number) =>
    plural(count, { one: '# server', other: '# servers' })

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
            action: openNode(node.id, t`Review`),
        })),
        ...relays.map(relay => ({
            id: `relay-${relay.id}`,
            name: isolate(relay.name),
            node: false,
            tlsMode: relay.panelTlsMode,
            keyStatus: relay.panelKeyStatus,
            action: {
                label: t`Review`,
                permission: 'anchors.read',
                link: { to: '/admin/relays' },
            } satisfies Action,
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
                permission: 'settings.read',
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
                action: item.action,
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
                permission: 'settings.read',
                link: { to: '/admin/settings/anchor' },
            },
        })
    }

    return items
}

/** What has stopped: the panel's own jobs, then nodes that don't answer. */
const outageItems = ({
    backgroundJobs,
    nodes,
}: OverviewData): AttentionItem[] => {
    const items: AttentionItem[] = []

    if (backgroundJobs) {
        const since = formatSince(new Date(backgroundJobs.since))

        items.push({
            id: 'background-jobs',
            tone: 'danger',
            icon: IconClockPause,
            title: t`Background jobs haven’t run since ${since}`,
            detail: backgroundJobs.schedulerStopped
                ? t`The scheduler has stopped, so statuses are out of date. Run “convoy restart scheduler” on the panel’s server.`
                : t`The worker has stopped or can’t keep up, so builds and power actions wait. Run “convoy restart worker” on the panel’s server.`,
        })
    }

    const down = nodes.filter(node => node.status === 'unreachable')

    if (down.length > MAX_OUTAGES) {
        const names = listNodes(down)
        const servers = serverCount(
            down.reduce((total, node) => total + node.servers, 0)
        )

        items.push({
            id: 'unreachable-nodes',
            tone: 'danger',
            icon: IconPlugConnectedX,
            title: plural(down.length, {
                one: '# node is unreachable',
                other: '# nodes are unreachable',
            }),
            detail: t`${servers} on ${names}.`,
            action: {
                label: t`Review`,
                permission: 'nodes.read',
                link: { to: '/admin/nodes' },
            },
        })

        return items
    }

    down.forEach(node => {
        const name = isolate(node.displayName)
        const servers = serverCount(node.servers)
        const since = node.lastSeenAt
            ? formatSince(new Date(node.lastSeenAt))
            : null

        items.push({
            id: `node-unreachable-${node.id}`,
            tone: 'danger',
            icon: IconPlugConnectedX,
            title: t`${name} is unreachable`,
            detail: since ? t`${servers}. Last seen ${since}.` : servers,
            action: openNode(node.id, t`Review`),
        })
    })

    return items
}

/** The one server that failed, by what failed on it. */
const failedTitle = ({ name: server, lifecycle }: ServerReference) => {
    const name = isolate(server)

    switch (lifecycle) {
        case 'migration_failed':
            return t`Moving ${name} failed`
        case 'deletion_failed':
            return t`Deleting ${name} failed`
        default:
            return t`Installing ${name} failed`
    }
}

/** Real problems worth surfacing, most severe first. Empty when all is well. */
const deriveAttention = (
    data: OverviewData,
    updates: AttentionItem[]
): AttentionItem[] => {
    const { summary, servers, backups, nodes } = data
    const { failedServers, flaggedClusters } = summary
    const flaggedServers = servers.flagged
    const failedBackups = backups.failed
    const items = outageItems(data)
    const { onlyFailed, onlyFlagged } = servers

    if (failedServers > 0) {
        items.push({
            id: 'failed-servers',
            tone: 'danger',
            icon: IconAlertTriangle,
            title: onlyFailed
                ? failedTitle(onlyFailed)
                : plural(failedServers, {
                      one: '# server with a failed operation',
                      other: '# servers with a failed operation',
                  }),
            detail: onlyFailed
                ? undefined
                : t`An install, migration or deletion that didn't finish.`,
            action: openServers('failed', onlyFailed),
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
            action: {
                label: t`Review`,
                permission: 'nodes.read',
                link: { to: '/admin/nodes' },
            },
        })
    }

    if (flaggedServers > 0) {
        const name = isolate(onlyFlagged?.name ?? '')

        items.push({
            id: 'flagged-servers',
            tone: 'danger',
            icon: IconAlertTriangle,
            title: onlyFlagged
                ? t`${name} is flagged`
                : plural(flaggedServers, {
                      one: '# server flagged',
                      other: '# servers flagged',
                  }),
            detail: onlyFlagged?.flagReason
                ? describeServerFlag(
                      onlyFlagged.flagReason,
                      onlyFlagged.flagProperties
                  )
                : t`What Proxmox has doesn’t match what Convoy recorded.`,
            action: openServers('flagged', onlyFlagged),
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
            action: {
                label: t`View`,
                permission: 'servers.read',
                link: { to: '/admin/policies/backups' },
            },
        })
    }

    items.push(...panelLinkItems(data))

    items.push(...updates.filter(item => item.tone === 'warning'))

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
                action: openNode(node.id, t`Review`),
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
                action: openNode(node.id, t`View`),
            })
        })

    // Last: a release behind is worth knowing about, but nothing is broken.
    // These rows are the dashboard's only update notices; there is no banner.
    items.push(...updates.filter(item => item.tone === 'info'))

    // Suspension is deliberate, not a fault, so it stays out of this list.
    // The lifecycle card counts it.
    return items
}

const openNodesWithUpdate = (kind: App.Enums.Node.NodeUpdateKind): Action => ({
    label: t`View`,
    permission: 'nodes.read',
    link: { to: '/admin/nodes', search: { updates: kind } } as LinkProps,
})

const updateItem = (
    notice: UpdateNotice
): Omit<AttentionItem, 'id' | 'onDismiss'> => {
    const { kind, version, nodes } = notice
    const only = nodes.length === 1 ? nodes[0]! : null
    const name = isolate(only?.displayName ?? '')
    const runs = only?.version ?? ''

    switch (kind) {
        case 'anchor':
            return notice.isSecurityUpdate
                ? {
                      tone: 'warning',
                      icon: IconAlertTriangle,
                      title: only
                          ? t`Security update for Anchor on ${name}`
                          : plural(nodes.length, {
                                one: 'Security update for Anchor on # node',
                                other: 'Security update for Anchor on # nodes',
                            }),
                      detail: only
                          ? t`${runs} can’t verify the panel’s replies.`
                          : t`Their version can’t verify the panel’s replies.`,
                      action: openNodesWithUpdate('anchor_security'),
                  }
                : {
                      tone: 'info',
                      icon: IconArrowUp,
                      title: t`Anchor ${version} is available`,
                      detail: plural(nodes.length, {
                          one: '# node runs an older version.',
                          other: '# nodes run an older version.',
                      }),
                      action: openNodesWithUpdate('anchor'),
                  }
        case 'proxmox':
            return {
                tone: 'info',
                icon: IconArrowUp,
                title: only
                    ? t`Proxmox VE ${version} for ${name}`
                    : plural(nodes.length, {
                          one: `Proxmox VE ${version} for # node`,
                          other: `Proxmox VE ${version} for # nodes`,
                      }),
                detail: only ? t`It runs ${runs}.` : listNodes(nodes),
                action: openNodesWithUpdate('proxmox'),
            }
        case 'panel': {
            const latestVersion = version
            const currentVersion = notice.currentVersion ?? ''

            return {
                tone: 'info',
                icon: IconArrowUp,
                title: t`Convoy ${latestVersion} is available`,
                detail: t`This panel is running ${currentVersion}.`,
                action: {
                    label: t`View`,
                    permission: 'settings.read',
                    link: { to: '/admin/settings/updates' },
                },
            }
        }
    }
}

/** What a fresh install (no servers yet) still has to set up. */
const deriveSetup = (
    data: OverviewData,
    updates: AttentionItem[]
): AttentionItem[] => {
    const { nodes } = data.summary

    return [
        ...outageItems(data),
        {
            id: 'setup-node',
            tone: 'info',
            icon: IconServer2,
            title: nodes > 0 ? t`Add another node` : t`Add a node`,
            detail: plural(nodes, {
                one: '# node enrolled.',
                other: '# nodes enrolled.',
            }),
            action: {
                label: t`Add node`,
                permission: 'nodes.manage',
                link: { to: '/admin/nodes/create' },
            },
        },
        ...(data.addresses.pools === 0
            ? [
                  {
                      id: 'setup-ip',
                      tone: 'info',
                      icon: IconNetwork,
                      title: t`Create an IP pool`,
                      action: {
                          label: t`View`,
                          permission: 'address-block-groups.read',
                          link: { to: '/admin/ipam' },
                      },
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
                      action: {
                          label: t`View`,
                          permission: 'isos.read',
                          link: { to: '/admin/isos' },
                      },
                  } satisfies AttentionItem,
              ]
            : []),
        {
            id: 'setup-team',
            tone: 'info',
            icon: IconUserPlus,
            title: t`Invite your team`,
            action: {
                label: t`View`,
                permission: 'users.read',
                link: { to: '/admin/users' },
            },
        },
        ...updates.filter(item => item.id === 'update-panel'),
    ]
}

interface Props {
    data: OverviewData
    /** A fresh install gets its setup steps instead of alerts. */
    isFresh: boolean
}

const NeedsAttentionCard = ({ data, isFresh }: Props) => {
    const notices = useUpdateNotices()
    const { mutate: dismiss } = useDismissUpdateNotice()
    const [showAll, setShowAll] = useState(false)
    const list = useRef<HTMLDivElement>(null)

    const updates: AttentionItem[] = (notices.data ?? []).map(notice => ({
        ...updateItem(notice),
        id:
            notice.kind === 'proxmox'
                ? `update-proxmox-${parseInt(notice.version)}`
                : `update-${notice.kind}`,
        onDismiss: () => dismiss(notice),
    }))

    // Without an answer there may be updates, which "All clear" would deny.
    if (notices.isLoadingError) {
        updates.push({
            id: 'updates-unknown',
            tone: 'info',
            icon: IconAlertTriangle,
            title: t`Couldn’t check for updates`,
            action: {
                label: t`Try again`,
                onClick: () => void notices.refetch(),
            },
        })
    }

    const current = isFresh
        ? deriveSetup(data, updates)
        : deriveAttention(data, updates)
    const items = useRowTransition(
        current,
        current.map(item => item.id),
        list
    )
    const title = isFresh ? t`Finish setup` : t`Needs attention`
    const visible = items.slice(0, MAX_VISIBLE)
    const shown = num(MAX_VISIBLE)
    const total = num(items.length)

    return (
        <Card ref={list} tabIndex={-1} className={'outline-none'}>
            <CardHeader>
                <CardTitle>{title}</CardTitle>
                {items.length > 0 && (
                    <CardAction>{num(items.length)}</CardAction>
                )}
            </CardHeader>
            {items.length === 0 ? (
                <CardContent className={'flex flex-col justify-center'}>
                    {notices.isPending ? (
                        <Skeleton className={'h-24'} />
                    ) : (
                        <SimpleEmptyState
                            illustration={'none'}
                            icon={IconCheck}
                            title={t`All clear`}
                        />
                    )}
                </CardContent>
            ) : (
                <CardContent variant={'rows'} as={'ul'} role={'list'}>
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
                        <Card tabIndex={-1} className={'outline-none'}>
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
