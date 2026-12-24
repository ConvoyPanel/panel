import { timesItsSize, usedTone } from '@/features/nodes/storages/capacity.ts'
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
    IconCertificate,
    IconCheck,
    IconClockPause,
    IconDatabase,
    IconDatabaseOff,
    IconKey,
    IconLockOpen,
    IconNetwork,
    IconPlugConnectedX,
    IconPower,
    IconRouteOff,
    IconServer2,
    IconShieldOff,
    IconWebhook,
    IconWorldPin,
} from '@tabler/icons-react'
import type { LinkProps } from '@tanstack/react-router'
import { differenceInCalendarDays, isPast } from 'date-fns'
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
import { missedStartReason } from './MissedStartRow'
import MissedStartsDialog from './MissedStartsDialog'
import { bytes, num } from './overview-helpers'

type OverviewData = App.Data.Admin.Overview.OverviewData
type ServerReference = App.Data.Admin.Overview.ServerReferenceData
type NodeMissedStarts = App.Data.Admin.Overview.NodeMissedStartsData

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

/** Red from where the storage lists draw its bar red. */
const fullStorageItem = (
    storage: OverviewData['fullStorages'][number]
): AttentionItem => {
    const name = isolate(storage.name)
    const node = isolate(storage.node ?? '')
    const percent = Math.round(storage.percent)
    const used = bytes(storage.used)
    const total = bytes(storage.total)
    const allocated = bytes(storage.allocated)
    const times = timesItsSize(storage.allocated, storage.total)
    const factor = times === null ? '' : num(times)

    return {
        // A local storage can be full on several nodes, each its own disk.
        id: `storage-full-${storage.id}-${storage.node ?? ''}`,
        tone: usedTone(storage.percent) ?? 'warning',
        icon: IconDatabase,
        title: storage.node
            ? t`${name} on ${node} is ${percent}% full`
            : t`${name} is ${percent}% full`,
        detail:
            times === null
                ? t`${used} of ${total} used.`
                : t`${used} of ${total} used. ${allocated} allocated, ${factor}× its size.`,
        action: {
            label: t`View`,
            permission: 'nodes.read',
            link: {
                to: '/admin/storage/$storageId',
                params: { storageId: String(storage.id) },
            } as LinkProps,
        },
    }
}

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

/** Why they are off, when it's the same for all of them or was an offline storage. */
const missedStartsDetail = ({ servers }: NodeMissedStarts) => {
    const [first] = servers
    const storages = [
        ...new Set(servers.flatMap(({ storage }) => storage ?? [])),
    ].sort()

    if (servers.length === 1) return first && missedStartReason(first)

    if (storages.length > 0) {
        const names = new Intl.ListFormat(i18n.locale).format(
            storages.map(name => isolate(name))
        )

        return plural(storages.length, {
            one: `Storage ${names} was offline.`,
            other: `Storages ${names} were offline.`,
        })
    }

    return servers.every(({ cause }) => cause === 'start_on_boot_off')
        ? t`Start on boot is off for them.`
        : t`Proxmox didn't start them again.`
}

/** The servers that ran before a node restarted and are off now, a row per node. */
const missedStartItems = (
    groups: NodeMissedStarts[],
    onView: (group: NodeMissedStarts) => void
): AttentionItem[] =>
    groups.map(group => {
        const { servers } = group
        const node = isolate(group.nodeName)
        const name = isolate(servers[0]?.name ?? '')

        return {
            id: `missed-starts-${group.nodeId}`,
            tone: 'danger',
            icon: IconPower,
            title:
                servers.length === 1
                    ? t`${name} didn't come back after ${node} restarted`
                    : plural(servers.length, {
                          one: `# server didn't come back after ${node} restarted`,
                          other: `# servers didn't come back after ${node} restarted`,
                      }),
            detail: missedStartsDetail(group),
            action: { label: t`View`, onClick: () => onView(group) },
        }
    })

const DEPLOYMENT_DOCS_URL =
    'https://github.com/ConvoyPanel/panel/blob/main/docs/deployment.md'

/** How long before it expires an admin hears about a certificate of their own. */
const CERTIFICATE_NOTICE_DAYS = 14

/** The panel's own install: its disk, its certificate, and the proxy in front of it. */
const panelItems = ({
    diskPercent,
    diskFree,
    certificateExpiresAt,
    untrustedProxy,
}: App.Data.Admin.Overview.PanelHealthData): AttentionItem[] => {
    const items: AttentionItem[] = []
    const guide = (section: string) => ({
        label: t`Guide`,
        href: `${DEPLOYMENT_DOCS_URL}#${section}`,
    })

    if (diskPercent !== null && diskPercent > 90) {
        // Rounded down: a disk that's 99.6% full still has something left.
        const percent = Math.floor(diskPercent)
        const free = bytes(diskFree ?? 0)

        items.push({
            id: 'panel-disk',
            tone: 'danger',
            icon: IconDatabase,
            title: t`The panel’s disk is ${percent}% full`,
            detail: t`${free} left. The panel stops when it’s full.`,
            action: guide('the-disk-is-full'),
        })
    }

    if (certificateExpiresAt) {
        const days = differenceInCalendarDays(certificateExpiresAt, new Date())
        const expired = isPast(certificateExpiresAt)

        if (expired || days <= CERTIFICATE_NOTICE_DAYS) {
            items.push({
                id: 'panel-certificate',
                tone: expired ? 'danger' : 'warning',
                icon: IconCertificate,
                title: expired
                    ? t`The panel’s certificate has expired`
                    : plural(days, {
                          0: 'The panel’s certificate expires today',
                          one: 'The panel’s certificate expires in # day',
                          other: 'The panel’s certificate expires in # days',
                      }),
                detail: t`Replace it on the panel’s machine, then run convoy up.`,
                action: guide('your-own-certificate'),
            })
        }
    }

    if (untrustedProxy) {
        items.push({
            id: 'panel-proxy',
            tone: 'warning',
            icon: IconRouteOff,
            title: t`The proxy at ${untrustedProxy} isn’t in TRUSTED_PROXIES`,
            detail: t`Sessions and the audit log have its address instead of the visitor’s.`,
            action: guide('your-own-proxy'),
        })
    }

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
    updates: AttentionItem[],
    onViewMissedStarts: (group: NodeMissedStarts) => void
): AttentionItem[] => {
    const { summary, servers, backups, nodes } = data
    const { failedServers, flaggedClusters } = summary
    const flaggedServers = servers.flagged
    const missingGuests = servers.missingGuests
    const failedBackups = backups.failed
    const items = [
        ...outageItems(data),
        ...missedStartItems(data.missedStarts, onViewMissedStarts),
    ]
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

    nodes
        .filter(node => node.hasQuorum === false)
        .forEach(node => {
            const name = isolate(node.displayName)

            items.push({
                id: `node-quorum-${node.id}`,
                tone: 'danger',
                icon: IconNetwork,
                title: t`No quorum on ${name}`,
                detail: t`Proxmox can't start or change servers there.`,
                action: openNode(node.id, t`Review`),
            })
        })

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
                : missingGuests > 0
                  ? plural(missingGuests, {
                        one: "# has no VM on its node. The server's page says what to do.",
                        other: "# have no VM on their node. The server's page says what to do.",
                    })
                  : t`What Proxmox has doesn’t match what Convoy recorded.`,
            action: openServers('flagged', onlyFlagged),
        })
    }

    const nearlyFull = data.fullStorages.map(storage =>
        fullStorageItem(storage)
    )

    items.push(...nearlyFull.filter(item => item.tone === 'danger'))

    data.offlineStorages.forEach(storage => {
        const name = isolate(storage.name)
        const nodes = new Intl.ListFormat(i18n.locale).format(
            storage.nodes.map(node => isolate(node))
        )

        items.push({
            id: `storage-offline-${storage.id}`,
            tone: 'danger',
            icon: IconDatabaseOff,
            title: t`Storage ${name} is offline on ${nodes}`,
            detail:
                storage.servers > 0
                    ? plural(storage.servers, {
                          one: '# server has a disk on it.',
                          other: '# servers have a disk on it.',
                      })
                    : undefined,
            action: {
                label: t`View`,
                permission: 'nodes.read',
                link: {
                    to: '/admin/storage/$storageId',
                    params: { storageId: String(storage.id) },
                } as LinkProps,
            },
        })
    })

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

    if (data.panel) items.push(...panelItems(data.panel))

    if (data.failingWebhooks > 0) {
        items.push({
            id: 'failing-webhooks',
            tone: 'danger',
            icon: IconWebhook,
            title: plural(data.failingWebhooks, {
                one: '# webhook failing',
                other: '# webhooks failing',
            }),
            detail: t`Every delivery has failed lately.`,
            action: {
                label: t`Review`,
                permission: 'settings.read',
                link: { to: '/admin/webhooks' },
            },
        })
    }

    items.push(...panelLinkItems(data))

    items.push(...updates.filter(item => item.tone === 'warning'))

    data.unappliedPolicies.forEach(policy => {
        const name = isolate(policy.name)
        const names = new Intl.ListFormat(i18n.locale).format(
            policy.nodes.map(node => isolate(node.name))
        )
        const error = policy.nodes.find(node => node.error)?.error

        items.push({
            id: `policy-unapplied-${policy.uuid}`,
            tone: 'danger',
            icon: IconShieldOff,
            title: t`Firewall policy ${name} not applied on ${names}`,
            detail:
                error ??
                plural(policy.nodes.length, {
                    one: 'The node didn’t answer. Convoy tries again when it’s back.',
                    other: 'The nodes didn’t answer. Convoy tries again when they’re back.',
                }),
            action: {
                label: t`Review`,
                permission: 'servers.read',
                link: { to: '/admin/policies/firewall' },
            },
        })
    })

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

    items.push(...nearlyFull.filter(item => item.tone === 'warning'))

    data.lowAddressPools.forEach(pool => {
        const name = isolate(pool.name)
        const left = num(pool.left)
        const total = num(pool.total)

        items.push({
            id: `pool-low-${pool.id}`,
            tone: 'warning',
            icon: IconWorldPin,
            title:
                pool.left === 0
                    ? t`${name} is out of addresses`
                    : t`${name} is running out of addresses`,
            detail: t`${left} of ${total} left.`,
            action: {
                label: t`View`,
                permission: 'address-block-groups.read',
                link: {
                    to: '/admin/ipam/$addressBlockGroupId',
                    params: { addressBlockGroupId: String(pool.id) },
                } as LinkProps,
            },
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

interface Props {
    data: OverviewData
    /** While the setup steps are shown, "All clear" has nothing to say. */
    hideWhenClear?: boolean
}

const NeedsAttentionCard = ({ data, hideWhenClear }: Props) => {
    const notices = useUpdateNotices()
    const { mutate: dismiss } = useDismissUpdateNotice()
    const [showAll, setShowAll] = useState(false)
    const [missedStarts, setMissedStarts] = useState<NodeMissedStarts | null>(
        null
    )
    const [showMissedStarts, setShowMissedStarts] = useState(false)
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

    const current = deriveAttention(data, updates, group => {
        setMissedStarts(group)
        setShowMissedStarts(true)
    })
    const items = useRowTransition(
        current,
        current.map(item => item.id),
        list
    )
    const visible = items.slice(0, MAX_VISIBLE)
    const shown = num(MAX_VISIBLE)
    const total = num(items.length)

    if (hideWhenClear && items.length === 0) return null

    return (
        <Card ref={list} tabIndex={-1} className={'outline-none'}>
            <CardHeader>
                <CardTitle>
                    <Trans>Needs attention</Trans>
                </CardTitle>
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

            <MissedStartsDialog
                group={missedStarts}
                open={showMissedStarts}
                onOpenChange={setShowMissedStarts}
            />

            <Sheet open={showAll} onOpenChange={setShowAll}>
                <SheetContent
                    side={'right'}
                    className={'flex w-full flex-col sm:max-w-md'}
                >
                    <SheetHeader>
                        <SheetTitle>
                            <Trans>Needs attention</Trans>
                        </SheetTitle>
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
