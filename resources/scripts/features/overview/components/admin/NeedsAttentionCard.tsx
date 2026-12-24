import {
    type UpdateNotice,
    useDismissUpdateNotice,
    useUpdateNotices,
} from '@/features/updates/api.ts'
import { cn } from '@/utils'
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
    IconDatabase,
    IconDatabaseOff,
    IconDisc,
    IconKey,
    IconLockOpen,
    IconNetwork,
    IconRouteOff,
    IconServer2,
    IconShieldOff,
    IconUserPlus,
    IconWebhook,
    IconX,
} from '@tabler/icons-react'
import { Link, type LinkProps } from '@tanstack/react-router'
import { differenceInCalendarDays, isPast } from 'date-fns'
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
    /** A page of the panel, or the docs when it's fixed outside of it. */
    action: { label: string; link: LinkProps } | { label: string; href: string }
    /** An update can be put off. A problem stays until it is fixed. */
    onDismiss?: () => void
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
    const { title } = item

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
                <span className={'text-foreground font-medium sm:truncate'}>
                    {title}
                </span>
                {item.detail && (
                    <span
                        className={
                            'text-hint text-muted-foreground sm:truncate'
                        }
                    >
                        {item.detail}
                    </span>
                )}
            </span>
            <span className={'flex shrink-0 items-center gap-1'}>
                <Button asChild variant={'outline'} size={'sm'}>
                    {'href' in item.action ? (
                        <a
                            href={item.action.href}
                            target={'_blank'}
                            rel={'noreferrer'}
                        >
                            {item.action.label}
                        </a>
                    ) : (
                        <Link {...item.action.link}>{item.action.label}</Link>
                    )}
                </Button>
                {item.onDismiss && (
                    <Button
                        variant={'ghost'}
                        size={'icon-sm'}
                        className={'-mr-1'}
                        aria-label={t`Dismiss: ${title}`}
                        title={t`Dismiss`}
                        onClick={item.onDismiss}
                    >
                        <IconX />
                    </Button>
                )}
            </span>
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

/** Real problems worth surfacing, most severe first. Empty when all is well. */
const deriveAttention = (
    data: OverviewData,
    updates: UpdateItems
): AttentionItem[] => {
    const { summary, servers, backups, nodes } = data
    const { failedServers, flaggedClusters } = summary
    const flaggedServers = servers.flagged
    const missingGuests = servers.missingGuests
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
                action: { label: t`Review`, link: nodeLink(node.id) },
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
            detail: missingGuests
                ? plural(missingGuests, {
                      one: "# has no VM on its node. The server's page says what to do.",
                      other: "# have no VM on their node. The server's page says what to do.",
                  })
                : t`Placement couldn't be reconciled automatically.`,
            action: { label: t`Review`, link: serversWith('flagged') },
        })
    }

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
            action: { label: t`View`, link: { to: '/admin/policies/backups' } },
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
            action: { label: t`Review`, link: { to: '/admin/webhooks' } },
        })
    }

    items.push(...panelLinkItems(data))

    if (updates.anchor_security) items.push(updates.anchor_security)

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
    // These rows are the dashboard's only update notices; there is no banner.
    items.push(
        ...[updates.anchor, updates.proxmox, updates.panel].filter(
            item => item !== undefined
        )
    )

    // Suspension is deliberate, not a fault, so it stays out of this list.
    // The lifecycle card counts it.
    return items
}

type UpdateItems = Partial<Record<UpdateNotice['kind'], AttentionItem>>

const nodesWithUpdate = (kind: App.Enums.Node.NodeUpdateKind) =>
    ({ to: '/admin/nodes', search: { updates: kind } }) as LinkProps

/** "eu-central-1 and us-east-2", in the reader's language. */
const listNodes = ({ nodes }: UpdateNotice) =>
    new Intl.ListFormat(i18n.locale).format(
        nodes.map(node => isolate(node.displayName))
    )

const updateItem = (
    notice: UpdateNotice
): Omit<AttentionItem, 'id' | 'onDismiss'> => {
    const { kind, version, nodes } = notice
    const only = nodes.length === 1 ? nodes[0]! : null
    const name = isolate(only?.displayName ?? '')

    switch (kind) {
        case 'anchor_security': {
            const agentVersion = only?.version ?? ''

            return {
                tone: 'warning',
                icon: IconAlertTriangle,
                title: only
                    ? t`Security update for Anchor on ${name}`
                    : plural(nodes.length, {
                          one: 'Security update for Anchor on # node',
                          other: 'Security update for Anchor on # nodes',
                      }),
                detail: only
                    ? t`${agentVersion} can’t verify the panel’s replies.`
                    : t`Their version can’t verify the panel’s replies.`,
                action: { label: t`View`, link: nodesWithUpdate('anchor') },
            }
        }
        case 'anchor':
            return {
                tone: 'info',
                icon: IconArrowUp,
                title: t`Anchor ${version} is available`,
                detail: plural(nodes.length, {
                    one: '# node runs an older version.',
                    other: '# nodes run an older version.',
                }),
                action: { label: t`View`, link: nodesWithUpdate('anchor') },
            }
        case 'proxmox':
            return {
                tone: 'info',
                icon: IconArrowUp,
                title: only
                    ? t`Proxmox VE update on ${name}`
                    : plural(nodes.length, {
                          one: 'Proxmox VE update on # node',
                          other: 'Proxmox VE updates on # nodes',
                      }),
                detail: only ? t`${version} is available.` : listNodes(notice),
                action: { label: t`View`, link: nodesWithUpdate('proxmox') },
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
                    link: { to: '/admin/settings/updates' },
                },
            }
        }
    }
}

/** What a fresh install (no servers yet) still has to set up. */
const deriveSetup = (
    data: OverviewData,
    updates: UpdateItems
): AttentionItem[] => {
    const { nodes } = data.summary

    return [
        ...(data.panel ? panelItems(data.panel) : []),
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
        ...(updates.panel ? [updates.panel] : []),
    ]
}

interface Props {
    data: OverviewData
    /** A fresh install gets its setup steps instead of alerts. */
    isFresh: boolean
}

const NeedsAttentionCard = ({ data, isFresh }: Props) => {
    const { data: notices } = useUpdateNotices()
    const { mutate: dismiss } = useDismissUpdateNotice()
    const [showAll, setShowAll] = useState(false)

    const updates: UpdateItems = Object.fromEntries(
        (notices ?? []).map(notice => [
            notice.kind,
            {
                ...updateItem(notice),
                id: `update-${notice.kind}`,
                onDismiss: () => dismiss(notice),
            },
        ])
    )
    const items = isFresh
        ? deriveSetup(data, updates)
        : deriveAttention(data, updates)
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
