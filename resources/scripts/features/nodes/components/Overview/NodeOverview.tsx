import PanelLinkAlerts from '@/features/anchors/components/PanelLinkAlerts.tsx'
import PanelLinkNotices from '@/features/anchors/components/PanelLinkNotices.tsx'
import Can from '@/features/auth/components/Can.tsx'
import {
    useCheckNode,
    useNode,
    useNodeStatus,
    useUnflagCluster,
} from '@/features/nodes/api.ts'
import { describeClusterFlag } from '@/features/nodes/cluster-flag-copy.ts'
import NodeStatusIndicator from '@/features/nodes/components/NodeStatusIndicator.tsx'
import ClusterCaNotice from '@/features/nodes/components/Overview/ClusterCaNotice.tsx'
import ConnectivityCard from '@/features/nodes/components/Overview/ConnectivityCard.tsx'
import FirewallNotice from '@/features/nodes/components/Overview/FirewallNotice.tsx'
import MissingGuestsNotice from '@/features/nodes/components/Overview/MissingGuestsNotice.tsx'
import NodeAccessNotices from '@/features/nodes/components/Overview/NodeAccessNotices.tsx'
import NodeActions from '@/features/nodes/components/Overview/NodeActions.tsx'
import QuorumNotice from '@/features/nodes/components/Overview/QuorumNotice.tsx'
import TechnicalDetails from '@/features/nodes/components/TechnicalDetails.tsx'
import { connectionErrorCopy } from '@/features/nodes/connection-errors.ts'
import { nodeGuestsQuery } from '@/features/nodes/guests.ts'
import type { Node, NodeStatus as NodeStatusData } from '@/types/node.ts'
import { cn } from '@/utils'
import { formatNumber } from '@/utils/format.ts'
import { getApiErrorCode, getApiErrorReason } from '@/utils/http.ts'
import { plural, t } from '@lingui/core/macro'
import { Trans } from '@lingui/react/macro'
import { useQuery } from '@tanstack/react-query'
import { Link } from '@tanstack/react-router'
import byteSize from 'byte-size'
import { formatDistanceToNowStrict } from 'date-fns'
import { ReactNode } from 'react'

import { mapConnectionErrorType } from '@/lib/transformers/node.ts'

import {
    Alert,
    AlertAction,
    AlertDescription,
    AlertTitle,
} from '@/components/ui/Alert'
import { Badge, Tag } from '@/components/ui/Badge.tsx'
import { Button } from '@/components/ui/Button'
import {
    Card,
    CardContent,
    CardDetail,
    CardHeader,
    CardTitle,
    cardContentVariants,
} from '@/components/ui/Card'
import { NoticeLine, NoticeList } from '@/components/ui/Notice'
import { PageToolbar } from '@/components/ui/PageToolbar'
import { LinearProgressBar } from '@/components/ui/Progress'
import Skeleton from '@/components/ui/Skeleton.tsx'
import { toast } from '@/components/ui/Toast'
import { Heading } from '@/components/ui/Typography'

type NodeStatus = NodeStatusData

/** `10.5 GiB` as its number and unit, so the unit can be set smaller. */
const sizeParts = (bytes: number) => {
    const { value, unit } = byteSize(bytes, { units: 'iec', precision: 1 })

    return { value: String(value), unit }
}

const formatBytes = (bytes: number) => {
    const { value, unit } = sizeParts(bytes)

    return `${value} ${unit}`
}

const formatDuration = (seconds: number) => {
    const days = Math.floor(seconds / 86_400)
    const hours = Math.floor((seconds % 86_400) / 3_600)
    const minutes = Math.floor((seconds % 3_600) / 60)

    return [days > 0 && t`${days}d`, hours > 0 && t`${hours}h`, t`${minutes}m`]
        .filter(Boolean)
        .join(' ')
}

const usagePercent = (used: number, total: number) =>
    total > 0 ? Math.min((used / total) * 100, 100) : 0

const formatPveVersion = (version: string) => version.split('/')[1] ?? version

/*
 * Hairlines between the cells of a two-column grid of figures: left of the
 * right-hand cells, above the second row.
 */
const quadrantRules = [
    '[&>*:nth-child(2)]:shadow-[inset_1px_0_0_var(--hairline)]',
    '[&>*:nth-child(3)]:shadow-[inset_0_1px_0_var(--hairline)]',
    '[&>*:nth-child(4)]:shadow-[inset_1px_0_0_var(--hairline),inset_0_1px_0_var(--hairline)]',
].join(' ')

/**
 * One live figure (Node board): a 13px label, the value at the figure size
 * with its unit set small after it, and a meter under it when the value is a
 * share of something.
 */
const Figure = ({
    label,
    value,
    unit,
    of,
    meter,
}: {
    label: string
    value: ReactNode
    unit?: string
    /** The total, after the unit: `/ 256 GiB`. */
    of?: string
    meter?: ReactNode
}) => (
    <div className={'flex min-w-0 flex-col gap-2 px-4 pt-3 pb-3.5'}>
        <span className={'text-hint text-muted-foreground'}>{label}</span>
        <span className={'text-figure text-foreground tabular-nums'}>
            {value}
            {unit && (
                <span
                    className={
                        'text-hint text-muted-foreground ml-[3px] font-normal tracking-normal'
                    }
                >
                    {unit}
                </span>
            )}
            {of && (
                <span
                    className={
                        'text-hint text-muted-foreground ml-1.5 font-normal tracking-normal whitespace-nowrap'
                    }
                >
                    {of}
                </span>
            )}
        </span>
        {meter}
    </div>
)

const LiveFigures = ({ status }: { status: NodeStatus }) => {
    const used = sizeParts(status.memory.used)

    return (
        <CardContent
            variant={'flush'}
            className={cn(
                '@container/figures grid grid-cols-2 overflow-hidden',
                quadrantRules
            )}
        >
            <Figure
                label={'CPU'}
                value={formatNumber(status.cpuUsage * 100, 1, {
                    fixed: true,
                })}
                unit={'%'}
                meter={
                    <LinearProgressBar
                        value={status.cpuUsage * 100}
                        aria-label={t`CPU usage`}
                        indicatorClassName={'bg-chart-cpu'}
                    />
                }
            />
            <Figure
                label={t`Memory`}
                value={used.value}
                unit={used.unit}
                of={`/ ${formatBytes(status.memory.total)}`}
                meter={
                    <LinearProgressBar
                        value={usagePercent(
                            status.memory.used,
                            status.memory.total
                        )}
                        aria-label={t`Memory usage`}
                        indicatorClassName={'bg-chart-memory'}
                    />
                }
            />
            <Figure
                label={t`Load average`}
                value={
                    // One line at any width: in a phone's half-width tile the
                    // three numbers step down a size instead of wrapping.
                    <span
                        className={
                            'whitespace-nowrap @max-[28rem]/figures:text-base'
                        }
                    >
                        {status.loadAverage
                            .map(value =>
                                formatNumber(value, 2, { fixed: true })
                            )
                            .join(' / ')}
                    </span>
                }
            />
            <Figure
                label={t`Uptime`}
                value={formatDuration(status.uptimeSeconds)}
            />
        </CardContent>
    )
}

const Allocation = ({ node }: { node: Node }) => {
    const limit = node.memory * (1 + node.memoryOverallocate / 100)

    return (
        <CardContent variant={'flush'} className={'overflow-hidden'}>
            <div className={'flex flex-col gap-2 px-4 pt-3 pb-3.5'}>
                <div className={'flex items-baseline justify-between gap-3'}>
                    <span className={'text-muted-foreground'}>
                        <Trans>Memory allocated</Trans>
                    </span>
                    <span className={'text-right tabular-nums'}>
                        <span className={'text-foreground font-medium'}>
                            {formatBytes(node.memoryAllocated)}
                        </span>{' '}
                        <span className={'text-hint text-muted-foreground'}>
                            / {formatBytes(limit)}
                        </span>
                    </span>
                </div>
                <LinearProgressBar
                    value={usagePercent(node.memoryAllocated, limit)}
                    aria-label={t`Memory allocated`}
                    indicatorClassName={'bg-chart-memory'}
                />
            </div>
            <dl
                className={
                    'grid grid-cols-3 shadow-[inset_0_1px_0_var(--hairline)] [&>*+*]:shadow-[inset_1px_0_0_var(--hairline)]'
                }
            >
                {[
                    {
                        id: 'memory',
                        label: t`Physical memory`,
                        value: formatBytes(node.memory),
                    },
                    {
                        id: 'overallocation',
                        label: t`Overallocation`,
                        value: `${node.memoryOverallocate}%`,
                    },
                    {
                        id: 'servers',
                        label: t`Servers`,
                        value: node.serversCount,
                    },
                ].map(({ id, label, value }) => (
                    <div
                        key={id}
                        className={'flex min-w-0 flex-col gap-0.5 px-4 py-3'}
                    >
                        <dt className={'text-hint text-muted-foreground'}>
                            {label}
                        </dt>
                        <dd
                            className={
                                'text-foreground font-medium tabular-nums'
                            }
                        >
                            {value}
                        </dd>
                    </div>
                ))}
            </dl>
        </CardContent>
    )
}

/** The System tray's rows are 40px, as on the Node board. */
const SystemRow = ({
    label,
    children,
}: {
    label: string
    children: ReactNode
}) => (
    <CardDetail label={label} className={'min-h-10'}>
        {children}
    </CardDetail>
)

const SystemRows = ({
    node,
    status,
}: {
    node: Node
    status: NodeStatus | undefined
}) => {
    const tls = node.shouldVerifyTls ? t`Enabled` : t`Disabled`
    // Standalone is an answer, not a blank. It also explains an empty
    // "Attach existing" list: a host in no cluster shares no storage.
    const cluster = node.clusterName ?? t`Standalone`

    if (!status) {
        return (
            <>
                <SystemRow label={t`Proxmox name`}>{node.name}</SystemRow>
                <SystemRow label={t`Cluster`}>{cluster}</SystemRow>
                {node.pveVersion && (
                    <SystemRow label={'Proxmox VE'}>
                        {node.pveVersion}
                    </SystemRow>
                )}
                <SystemRow label={t`Node TLS verification`}>{tls}</SystemRow>
            </>
        )
    }

    const { socketCount, coreCount, cpuCount } = status.cpu

    return (
        <>
            <SystemRow label={t`Processor`}>{status.cpu.model}</SystemRow>
            <SystemRow label={t`Topology`}>
                {plural(socketCount, {
                    one: '# socket',
                    other: '# sockets',
                })}{' '}
                /{' '}
                {plural(coreCount, {
                    one: '# core',
                    other: '# cores',
                })}{' '}
                /{' '}
                {plural(cpuCount, {
                    one: '# thread',
                    other: '# threads',
                })}
            </SystemRow>
            <SystemRow label={t`Root filesystem`}>
                {formatBytes(status.rootFilesystem.used)} /{' '}
                {formatBytes(status.rootFilesystem.total)}
            </SystemRow>
            <SystemRow label={t`Cluster`}>{cluster}</SystemRow>
            <SystemRow label={'Proxmox VE'}>
                {formatPveVersion(status.pveVersion)}
            </SystemRow>
            <SystemRow label={t`Kernel`}>{status.kernel.release}</SystemRow>
            <SystemRow label={t`Boot mode`}>
                {[
                    status.boot.mode === 'efi' ? 'EFI' : t`Legacy BIOS`,
                    status.boot.secureBoot && t`Secure Boot`,
                ]
                    .filter(Boolean)
                    .join(' · ')}
            </SystemRow>
            <SystemRow label={t`Node TLS verification`}>{tls}</SystemRow>
        </>
    )
}

/** Left out when every VM on the node is in Convoy, which is the usual case. */
const UnmanagedGuestsRow = ({ nodeId }: { nodeId: number }) => {
    const { data } = useQuery(nodeGuestsQuery(nodeId))

    if (!data?.unmanagedCount) {
        return null
    }

    return (
        <SystemRow label={t`VMs not in Convoy`}>
            {data.unmanagedCount}{' '}
            <Can permission='servers.manage'>
                <Link
                    to={'/admin/servers/import'}
                    className={'ml-1 underline underline-offset-2'}
                >
                    <Trans>Import</Trans>
                </Link>
            </Can>
        </SystemRow>
    )
}

/**
 * The cluster identity flag, inside the card it is about: System holds the
 * node's cluster. While it stands, storage adoption and placement checks for
 * the whole cluster are on hold, so the way to confirm it sits right on it.
 * Confirming adopts the members Proxmox reports. When Convoy has other nodes
 * in the same cluster, the reported ones get a cluster of their own.
 */
const ClusterFlagNotice = ({ node }: { node: Node }) => {
    const unflagCluster = useUnflagCluster()

    return (
        <Alert variant={'destructive'}>
            <AlertTitle>
                <Trans>Cluster identity flagged</Trans>
            </AlertTitle>
            <AlertDescription>
                {node.clusterFlagReason &&
                    describeClusterFlag(
                        node.clusterFlagReason,
                        node.clusterFlagProperties
                    )}
            </AlertDescription>
            <Can permission='nodes.manage'>
                <AlertAction>
                    <Button
                        variant={'outline'}
                        size={'sm'}
                        loading={unflagCluster.isPending}
                        onClick={() =>
                            node.clusterId !== null &&
                            unflagCluster.mutate(node.clusterId, {
                                onSuccess: () =>
                                    toast.add({
                                        title: t`Members confirmed`,
                                        type: 'success',
                                    }),
                                onError: e =>
                                    toast.add({
                                        title: t`Couldn't confirm the members`,
                                        description: getApiErrorReason(e),
                                        type: 'error',
                                    }),
                            })
                        }
                    >
                        <Trans>Confirm members</Trans>
                    </Button>
                </AlertAction>
            </Can>
        </Alert>
    )
}

interface NodeOverviewProps {
    nodeId: number
}

const NodeOverview = ({ nodeId }: NodeOverviewProps) => {
    const { data: node } = useNode(nodeId)

    /*
     * The poller already knows this node does not answer, and it wrote that to
     * the row within the last minute. Asking PVE anyway does not discover
     * anything new, so the live call waits until the stored status, which this
     * page keeps up to date, says that the node is back. "Check now" asks in
     * between.
     */
    const isKnownUnreachable = node?.status === 'unreachable'
    const {
        data: status,
        isError: isStatusError,
        error: statusError,
    } = useNodeStatus(nodeId, node !== undefined && !isKnownUnreachable)
    const checkNode = useCheckNode(nodeId)
    const isFailing = isKnownUnreachable || isStatusError
    const liveStatus = isFailing ? undefined : status

    /*
     * One cause, from whichever source actually knows it: the `status_code`
     * the poller stored, or the code the endpoint classified via
     * `NodeUnreachableException`. Both run through the connection test's copy,
     * so an untrusted certificate reads the same sentence here as it did when
     * the node was added.
     */
    const failureCode = isKnownUnreachable
        ? (node?.statusCode ?? null)
        : isStatusError
          ? getApiErrorCode(statusError)
          : null
    const failure = isFailing
        ? connectionErrorCopy(mapConnectionErrorType(failureCode ?? ''))
        : null

    const check = () =>
        checkNode.mutate(undefined, {
            onError: error =>
                toast.add({
                    title: connectionErrorCopy(
                        mapConnectionErrorType(getApiErrorCode(error) ?? '')
                    ).title,
                    type: 'error',
                }),
        })

    return (
        <>
            {node ? (
                <div className={'flex min-w-0 flex-col gap-1.5'}>
                    <Heading className={'break-words'}>
                        <bdi>{node.displayName}</bdi>
                    </Heading>
                    {/* The stored status, through the same indicator the
                        Nodes table uses. It takes a second failed check to
                        change, and until then this page's own request knows
                        better. */}
                    <div
                        className={
                            'text-muted-foreground flex min-w-0 flex-wrap items-center gap-x-3 gap-y-1'
                        }
                    >
                        <NodeStatusIndicator
                            node={
                                failureCode && !isKnownUnreachable
                                    ? {
                                          ...node,
                                          status: 'unreachable',
                                          statusCode: failureCode,
                                      }
                                    : node
                            }
                        />
                        {!node.isAcceptingServers && (
                            <Badge variant={'warning'} className={'-my-px'}>
                                <Trans>Not taking servers</Trans>
                            </Badge>
                        )}
                        <span
                            aria-hidden
                            className={'bg-placeholder size-[3px] rounded-full'}
                        />
                        <span className={'min-w-0 break-all'}>{node.fqdn}</span>
                        {node.tags.length > 0 && (
                            <span className={'flex flex-wrap gap-1'}>
                                {node.tags.map(tag => (
                                    <Tag key={tag}>{tag}</Tag>
                                ))}
                            </span>
                        )}
                    </div>
                </div>
            ) : (
                <div className={'flex flex-col gap-1.5'}>
                    <Skeleton className={'h-8 w-48'} />
                    <Skeleton className={'h-5 w-72'} />
                </div>
            )}

            <PageToolbar actions={node && <NodeActions node={node} />}>
                {node && (
                    <NoticeList>
                        {node.pendingClusterCaFingerprint && (
                            <ClusterCaNotice node={node} />
                        )}
                        {!node.clusterFirewallError && (
                            <FirewallNotice node={node} />
                        )}
                        {node.addressInUse && (
                            <NoticeLine>
                                <Trans>
                                    The panel can’t look up {node.fqdn} and uses
                                    the last address that worked,{' '}
                                    {node.addressInUse}. If the panel’s machine
                                    has just restarted, run{' '}
                                    <code>convoy restart</code> there.
                                </Trans>
                            </NoticeLine>
                        )}
                        <PanelLinkNotices
                            kind={'node'}
                            tlsMode={node.agentPanelTlsMode}
                            keyStatus={node.agentPanelKeyStatus}
                            pinCommand={node.agentPanelKeyCommand}
                        />
                        <NodeAccessNotices nodeId={node.id} />
                    </NoticeList>
                )}
            </PageToolbar>

            {node && <QuorumNotice node={node} />}
            {node && <MissingGuestsNotice nodeId={node.id} />}
            {node?.clusterFirewallError && <FirewallNotice node={node} />}
            {node && (
                <PanelLinkAlerts
                    kind={'node'}
                    tlsMode={node.agentPanelTlsMode}
                    keyStatus={node.agentPanelKeyStatus}
                    pinCommand={node.agentPanelKeyCommand}
                />
            )}

            <div
                className={
                    'grid grid-cols-1 items-start gap-5 @4xl:grid-cols-[minmax(0,1.45fr)_minmax(0,1fr)]'
                }
            >
                <div className={'flex min-w-0 flex-col gap-5'}>
                    <Card>
                        <CardHeader>
                            <CardTitle>
                                <Trans>Live resources</Trans>
                            </CardTitle>
                        </CardHeader>
                        {liveStatus ? (
                            <LiveFigures status={liveStatus} />
                        ) : failure ? (
                            // The card that lost its data says why, in the
                            // space it already has.
                            <CardContent variant={'field'}>
                                <Alert variant={'destructive'}>
                                    <AlertTitle>{failure.title}</AlertTitle>
                                    <AlertDescription
                                        className={'flex flex-col gap-2'}
                                    >
                                        <span>{failure.description}</span>
                                        <span>
                                            {node?.lastSeenAt ? (
                                                <Trans>
                                                    Last seen{' '}
                                                    {formatDistanceToNowStrict(
                                                        node.lastSeenAt,
                                                        { addSuffix: true }
                                                    )}
                                                    . Convoy checks again every
                                                    minute.
                                                </Trans>
                                            ) : (
                                                <Trans>
                                                    Convoy checks again every
                                                    minute.
                                                </Trans>
                                            )}
                                        </span>
                                        {node?.statusMessage && (
                                            <TechnicalDetails>
                                                {node.statusMessage}
                                            </TechnicalDetails>
                                        )}
                                    </AlertDescription>
                                    <AlertAction>
                                        <Button
                                            variant={'outline'}
                                            size={'sm'}
                                            loading={checkNode.isPending}
                                            onClick={check}
                                        >
                                            <Trans>Check now</Trans>
                                        </Button>
                                    </AlertAction>
                                </Alert>
                            </CardContent>
                        ) : (
                            <CardContent>
                                <Skeleton className={'h-36 w-full'} />
                            </CardContent>
                        )}
                    </Card>

                    <Card>
                        <CardHeader>
                            <CardTitle>
                                <Trans>Allocation</Trans>
                            </CardTitle>
                        </CardHeader>
                        {node ? (
                            <Allocation node={node} />
                        ) : (
                            <CardContent>
                                <Skeleton className={'h-24 w-full'} />
                            </CardContent>
                        )}
                    </Card>
                </div>

                <div className={'flex min-w-0 flex-col gap-5'}>
                    <Card>
                        <CardHeader>
                            <CardTitle>
                                <Trans>System</Trans>
                            </CardTitle>
                        </CardHeader>
                        {node && (liveStatus || failure) ? (
                            <CardContent
                                variant={'flush'}
                                className={'flex flex-col overflow-clip'}
                            >
                                {node.clusterFlaggedAt && (
                                    <div
                                        className={
                                            'p-3 shadow-[inset_0_-1px_0_var(--hairline)]'
                                        }
                                    >
                                        <ClusterFlagNotice node={node} />
                                    </div>
                                )}
                                <dl
                                    className={cardContentVariants({
                                        variant: 'rows',
                                    })}
                                >
                                    <SystemRows
                                        node={node}
                                        status={liveStatus}
                                    />
                                    <UnmanagedGuestsRow nodeId={node.id} />
                                </dl>
                            </CardContent>
                        ) : (
                            <CardContent>
                                <Skeleton className={'h-40 w-full'} />
                            </CardContent>
                        )}
                    </Card>
                </div>

                {/* Its diagram needs the page's width, so it spans both columns. */}
                <ConnectivityCard
                    nodeId={nodeId}
                    className={'@4xl:col-span-2'}
                />
            </div>
        </>
    )
}

export default NodeOverview
