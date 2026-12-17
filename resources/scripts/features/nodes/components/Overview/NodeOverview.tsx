import {
    useApproveClusterCa,
    useNode,
    useNodeStatus,
    useUnflagCluster,
} from '@/features/nodes/api.ts'
import { describeClusterFlag } from '@/features/nodes/cluster-flag-copy.ts'
import NodeStatusIndicator from '@/features/nodes/components/NodeStatusIndicator.tsx'
import ConnectivityCard from '@/features/nodes/components/Overview/ConnectivityCard.tsx'
import { connectionErrorCopy } from '@/features/nodes/connection-errors.ts'
import useNodeDeletion from '@/features/nodes/hooks/use-node-deletion.ts'
import type { Node, NodeStatus as NodeStatusData } from '@/types/node.ts'
import { cn } from '@/utils'
import { getApiErrorCode } from '@/utils/http.ts'
import { useNavigate } from '@tanstack/react-router'
import byteSize from 'byte-size'
import { ReactNode, useState } from 'react'

import { mapConnectionErrorType } from '@/lib/transformers/node.ts'

import {
    Alert,
    AlertAction,
    AlertDescription,
    AlertTitle,
} from '@/components/ui/Alert'
import { Tag } from '@/components/ui/Badge.tsx'
import { Button } from '@/components/ui/Button'
import {
    Card,
    CardContent,
    CardDetail,
    CardHeader,
    CardTitle,
    cardContentVariants,
} from '@/components/ui/Card'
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

    return [days > 0 && `${days}d`, hours > 0 && `${hours}h`, `${minutes}m`]
        .filter(Boolean)
        .join(' ')
}

const usagePercent = (used: number, total: number) =>
    total > 0 ? Math.min((used / total) * 100, 100) : 0

const formatPveVersion = (version: string) => version.split('/')[1] ?? version

const count = (n: number, one: string, many = `${one}s`) =>
    `${n} ${n === 1 ? one : many}`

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
                value={(status.cpuUsage * 100).toFixed(1)}
                unit={'%'}
                meter={
                    <LinearProgressBar
                        value={status.cpuUsage * 100}
                        aria-label={'CPU usage'}
                        indicatorClassName={'bg-chart-cpu'}
                    />
                }
            />
            <Figure
                label={'Memory'}
                value={used.value}
                unit={used.unit}
                of={`/ ${formatBytes(status.memory.total)}`}
                meter={
                    <LinearProgressBar
                        value={usagePercent(
                            status.memory.used,
                            status.memory.total
                        )}
                        aria-label={'Memory usage'}
                        indicatorClassName={'bg-chart-memory'}
                    />
                }
            />
            <Figure
                label={'Load average'}
                value={
                    // One line at any width: in a phone's half-width tile the
                    // three numbers step down a size instead of wrapping.
                    <span
                        className={
                            'whitespace-nowrap @max-[28rem]/figures:text-base'
                        }
                    >
                        {status.loadAverage
                            .map(value => value.toFixed(2))
                            .join(' / ')}
                    </span>
                }
            />
            <Figure
                label={'Uptime'}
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
                        Memory committed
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
                    aria-label={'Committed memory'}
                    indicatorClassName={'bg-chart-memory'}
                />
            </div>
            <dl
                className={
                    'grid grid-cols-3 shadow-[inset_0_1px_0_var(--hairline)] [&>*+*]:shadow-[inset_1px_0_0_var(--hairline)]'
                }
            >
                {[
                    ['Physical memory', formatBytes(node.memory)],
                    ['Overallocation', `${node.memoryOverallocate}%`],
                    ['Servers', node.serversCount],
                ].map(([label, value]) => (
                    <div
                        key={label}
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
    const tls = node.shouldVerifyTls ? 'Enabled' : 'Disabled'
    // Standalone is an answer, not a blank. It also explains an empty
    // "Attach existing" list: a host in no cluster shares no storage.
    const cluster = node.clusterName ?? 'Standalone'

    if (!status) {
        return (
            <>
                <SystemRow label={'Proxmox name'}>{node.name}</SystemRow>
                <SystemRow label={'Cluster'}>{cluster}</SystemRow>
                <SystemRow label={'TLS verification'}>{tls}</SystemRow>
            </>
        )
    }

    return (
        <>
            <SystemRow label={'Processor'}>{status.cpu.model}</SystemRow>
            <SystemRow label={'Topology'}>
                {count(status.cpu.socketCount, 'socket')} /{' '}
                {count(status.cpu.coreCount, 'core')} /{' '}
                {count(status.cpu.cpuCount, 'thread')}
            </SystemRow>
            <SystemRow label={'Root filesystem'}>
                {formatBytes(status.rootFilesystem.used)} /{' '}
                {formatBytes(status.rootFilesystem.total)}
            </SystemRow>
            <SystemRow label={'Cluster'}>{cluster}</SystemRow>
            <SystemRow label={'Proxmox VE'}>
                {formatPveVersion(status.pveVersion)}
            </SystemRow>
            <SystemRow label={'Kernel'}>{status.kernel.release}</SystemRow>
            <SystemRow label={'Boot mode'}>
                {status.boot.mode === 'efi' ? 'EFI' : 'Legacy BIOS'}
                {status.boot.secureBoot ? ' · Secure Boot' : ''}
            </SystemRow>
            <SystemRow label={'TLS verification'}>{tls}</SystemRow>
        </>
    )
}

/**
 * The cluster identity flag, inside the card it is about: System holds the
 * node's cluster. While it stands, storage adoption and placement checks for
 * the whole cluster are on hold, so the way to confirm it sits right on it.
 * Confirming adopts the members Proxmox reports.
 */
const ClusterFlagNotice = ({ node }: { node: Node }) => {
    const unflagCluster = useUnflagCluster()

    return (
        <Alert variant={'destructive'}>
            <AlertTitle>Cluster identity flagged</AlertTitle>
            <AlertDescription>
                {node.clusterFlagReason &&
                    describeClusterFlag(
                        node.clusterFlagReason,
                        node.clusterFlagProperties
                    )}
            </AlertDescription>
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
                                    title: 'Members confirmed',
                                    type: 'success',
                                }),
                            onError: () =>
                                toast.add({
                                    title: "Couldn't confirm the members",
                                    type: 'error',
                                }),
                        })
                    }
                >
                    Confirm members
                </Button>
            </AlertAction>
        </Alert>
    )
}

/**
 * A cluster CA the node's agent reported that the panel couldn't verify over
 * a connection its saved CA checks. The saved CA stays in use until an admin
 * compares the fingerprint with the node's and approves it.
 */
const ClusterCaNotice = ({ node }: { node: Node }) => {
    const approve = useApproveClusterCa()

    return (
        <Alert variant={'warning'}>
            <AlertTitle>Cluster CA changed</AlertTitle>
            <AlertDescription className={'space-y-2'}>
                <p>
                    Convoy couldn’t verify the new CA, so it still uses the
                    current one.
                </p>
                <dl
                    className={
                        'grid grid-cols-[auto_minmax(0,1fr)] gap-x-3 gap-y-1'
                    }
                >
                    <dt>Current</dt>
                    <dd className={'font-mono text-xs break-all'}>
                        {node.clusterCaFingerprint}
                    </dd>
                    <dt>New</dt>
                    <dd className={'font-mono text-xs break-all'}>
                        {node.pendingClusterCaFingerprint}
                    </dd>
                </dl>
                <p>
                    On the node:{' '}
                    <code className={'font-mono text-xs break-all'}>
                        openssl x509 -noout -fingerprint -sha256 -in
                        /etc/pve/pve-root-ca.pem
                    </code>
                </p>
            </AlertDescription>
            <AlertAction>
                <Button
                    variant={'outline'}
                    size={'sm'}
                    loading={approve.isPending}
                    onClick={() =>
                        approve.mutate(node.id, {
                            onSuccess: () =>
                                toast.add({
                                    title: 'New CA approved',
                                    type: 'success',
                                }),
                            onError: () =>
                                toast.add({
                                    title: "Couldn't approve the new CA",
                                    type: 'error',
                                }),
                        })
                    }
                >
                    Approve
                </Button>
            </AlertAction>
        </Alert>
    )
}

interface NodeOverviewProps {
    nodeId: number
}

const NodeOverview = ({ nodeId }: NodeOverviewProps) => {
    const { data: node } = useNode(nodeId)
    const navigate = useNavigate()
    const { confirmAndDelete } = useNodeDeletion({
        // This page is about to 404, so leave for the list.
        onDeleted: () => void navigate({ to: '/admin/nodes' }),
    })

    /*
     * The poller already knows this node does not answer, and it wrote that to
     * the row within the last minute. Asking PVE anyway does not discover
     * anything new -- it just occupies a worker for the whole connect timeout,
     * on mount and again every 30s, on precisely the nodes that take longest to
     * fail. So the live call is suppressed while the stored status says
     * `unreachable`, and the cards render the cause the poller already
     * classified.
     *
     * Only `unreachable` suppresses it. `unknown` means nobody has asked yet,
     * and one call for one node is a reasonable way to find out.
     */
    const [checkRequested, setCheckRequested] = useState(false)
    const isKnownUnreachable = node?.status === 'unreachable'
    const shouldCheck = !isKnownUnreachable || checkRequested

    const {
        data: status,
        isError: isStatusError,
        error: statusError,
        isFetching: isStatusFetching,
        refetch: refetchStatus,
    } = useNodeStatus(nodeId, shouldCheck)
    const liveStatus = isStatusError ? undefined : status

    /*
     * One cause, from whichever source actually knows it. Suppressed: the
     * `status_code` the poller stored. Attempted and failed: the code the
     * endpoint classified via `NodeUnreachableException`. Both run through the
     * connection test's copy, so an untrusted certificate reads the same
     * sentence here as it did when the node was added.
     */
    const failure = !shouldCheck
        ? connectionErrorCopy(mapConnectionErrorType(node?.statusCode ?? ''))
        : isStatusError
          ? connectionErrorCopy(
                mapConnectionErrorType(getApiErrorCode(statusError) ?? '')
            )
          : null

    return (
        <>
            {node ? (
                <div className={'flex min-w-0 flex-col gap-1.5'}>
                    <Heading className={'break-words'}>
                        {node.displayName}
                    </Heading>
                    {/* Reachability is the stored status, through the same
                        indicator the Nodes table uses, not whether this
                        page's own request happened to succeed. */}
                    <div
                        className={
                            'text-muted-foreground flex min-w-0 flex-wrap items-center gap-x-3 gap-y-1'
                        }
                    >
                        <NodeStatusIndicator node={node} />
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

            <PageToolbar
                actions={
                    <Button
                        variant={'destructiveOutline'}
                        disabled={!node}
                        onClick={() => node && confirmAndDelete(node)}
                    >
                        Delete
                    </Button>
                }
            />

            {/* Full width: the fingerprints are long, and every request to
                the node depends on which CA it is checked against. */}
            {node?.pendingClusterCaFingerprint && (
                <ClusterCaNotice node={node} />
            )}

            <div
                className={
                    'grid grid-cols-1 items-start gap-5 @4xl:grid-cols-[minmax(0,1.45fr)_minmax(0,1fr)]'
                }
            >
                <div className={'flex min-w-0 flex-col gap-5'}>
                    <Card>
                        <CardHeader>
                            <CardTitle>Live resources</CardTitle>
                        </CardHeader>
                        {liveStatus ? (
                            <LiveFigures status={liveStatus} />
                        ) : failure ? (
                            // The card that lost its data says why, in the
                            // space it already has.
                            <CardContent variant={'field'}>
                                <Alert variant={'destructive'}>
                                    <AlertTitle>{failure.title}</AlertTitle>
                                    <AlertDescription>
                                        {failure.description}
                                    </AlertDescription>
                                    <AlertAction>
                                        <Button
                                            variant={'outline'}
                                            size={'sm'}
                                            loading={isStatusFetching}
                                            onClick={() =>
                                                shouldCheck
                                                    ? refetchStatus()
                                                    : setCheckRequested(true)
                                            }
                                        >
                                            {/* Suppressed, this is the only
                                                thing that asks the node, so it
                                                says what it does. "Retry"
                                                would imply something had been
                                                tried here and failed. */}
                                            {shouldCheck
                                                ? 'Retry'
                                                : 'Check anyway'}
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
                            <CardTitle>Allocation</CardTitle>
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
                            <CardTitle>System</CardTitle>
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
