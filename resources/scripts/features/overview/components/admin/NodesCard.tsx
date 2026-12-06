import {
    IconAlertTriangle,
    IconServer2,
    IconServerBolt,
} from '@tabler/icons-react'
import { Link } from '@tanstack/react-router'

import { buttonVariants } from '@/components/ui/Button'
import { Card } from '@/components/ui/Card'
import { CardTable, CardTableColumn } from '@/components/ui/CardTable'
import { SimpleEmptyState } from '@/components/ui/EmptyStates'
import { LinearProgressBar } from '@/components/ui/Progress'
import { StatusDot } from '@/components/ui/Status'
import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from '@/components/ui/Tooltip'

import {
    bytes,
    capacityTone,
    meterIndicatorClass,
    num,
} from './overview-helpers'

type NodeSummary = App.Data.Admin.Overview.NodeSummaryData
type ResourceUsage = App.Data.Admin.Overview.ResourceUsageData

/**
 * A meter and its figure on one line (Dashboard board, Nodes card). The fill
 * is the resource's series colour until it runs hot, then the capacity tone.
 * The exact figures are on hover: the cell has room for the bar and the
 * percentage, not for "5.1 GiB / 8 GiB" as well.
 */
const Usage = ({
    usage,
    label,
    series,
    detail,
}: {
    usage: ResourceUsage
    label: string
    series: string
    detail?: string
}) => {
    const tone = capacityTone(usage.percent)

    return (
        <div
            className='flex min-w-28 items-center gap-2.5'
            title={[`${bytes(usage.used)} of ${bytes(usage.total)}`, detail]
                .filter(Boolean)
                .join(', ')}
        >
            <LinearProgressBar
                value={Math.min(usage.percent, 100)}
                aria-label={`${label}: ${Math.round(usage.percent)}%`}
                className='flex-1'
                indicatorClassName={
                    tone === 'normal' ? series : meterIndicatorClass[tone]
                }
            />
            <span className='text-hint w-[34px] shrink-0 text-right tabular-nums'>
                {Math.round(usage.percent)}%
            </span>
        </div>
    )
}

/**
 * A metric we couldn't poll gets the conventional table dash rather than an
 * empty meter: a zeroed bar reads as "nothing is in use", which is a very
 * different claim from "we don't know". The row's single warning marker
 * carries the explanation, so the cells themselves stay quiet.
 */
const NoMetric = () => (
    <span className='text-muted-foreground'>
        <span aria-hidden>—</span>
        <span className='sr-only'>Unavailable</span>
    </span>
)

/**
 * Every datastore on the node as one figure.
 *
 * A meter per store would make this cell grow without bound, and the card is
 * meant to be read at a glance across a fleet. The per-store breakdown lives
 * on the node's Storages tab.
 *
 * A node with no datastores falls back to the host's root filesystem rather
 * than an empty cell.
 */
const NodeStorage = ({ node }: { node: NodeSummary }) => {
    if (!node.resources) {
        return <NoMetric />
    }

    const { storage, datastoreCount, unreadableDatastores } = node.resources

    if (datastoreCount === 0) {
        return (
            <Usage
                usage={node.resources.disk}
                label={`Root filesystem used on ${node.displayName}`}
                series='bg-chart-disk'
                detail='root filesystem, no datastores reported'
            />
        )
    }

    return (
        <Usage
            usage={storage}
            label={`Storage used on ${node.displayName}`}
            series='bg-chart-disk'
            detail={
                `across ${num(datastoreCount)} datastore${datastoreCount === 1 ? '' : 's'}` +
                (unreadableDatastores > 0
                    ? `, ${num(unreadableDatastores)} unreadable`
                    : '')
            }
        />
    )
}

/**
 * When the poll failed, a single warning that explains every dash in the row
 * at once, instead of a marker in each metric cell.
 */
const SnapshotMeta = () => (
    <Tooltip>
        {/* A real trigger element (not `asChild` over a span) so the
            explanation is reachable by keyboard. */}
        <TooltipTrigger className='text-warning flex shrink-0 cursor-help items-center'>
            <IconAlertTriangle className='size-3.5' aria-hidden />
            <span className='sr-only'>Metrics unavailable</span>
        </TooltipTrigger>
        <TooltipContent className='max-w-64'>
            Couldn&apos;t fetch resource usage from this node. Memory and
            storage figures are unknown until it reports again.
        </TooltipContent>
    </Tooltip>
)

const columns: CardTableColumn<NodeSummary>[] = [
    {
        key: 'node',
        className: 'w-[40%]',
        headerClassName: 'w-[40%]',
        cell: node => (
            <span className='flex min-w-0 items-center gap-2'>
                <span
                    aria-hidden
                    className='bg-hover text-muted-foreground grid size-5 shrink-0 place-items-center rounded-[5px]'
                >
                    <IconServer2 className='size-[13px]' stroke={1.75} />
                </span>
                <span className='text-foreground truncate font-medium'>
                    {node.displayName}
                </span>
                {/* A healthy host is marked by the absence of a marker: the
                    card exists to find the one node in trouble. */}
                {node.status !== 'online' && (
                    <StatusDot
                        tone={
                            node.status === 'unreachable' ? 'danger' : 'unknown'
                        }
                        strong={node.status === 'unreachable'}
                        className='text-hint'
                    >
                        {node.status === 'unreachable'
                            ? 'Unreachable'
                            : 'Unknown'}
                    </StatusDot>
                )}
                {!node.resources && <SnapshotMeta />}
            </span>
        ),
    },
    {
        key: 'servers',
        header: 'Servers',
        className: 'tabular-nums',
        cell: node => num(node.servers),
    },
    {
        key: 'memory',
        header: 'Memory',
        className: 'w-[30%]',
        headerClassName: 'w-[30%]',
        cell: node =>
            node.resources ? (
                <Usage
                    usage={node.resources.memory}
                    label={`Memory used on ${node.displayName}`}
                    series='bg-chart-memory'
                    detail={`${bytes(node.memory.allocated)} committed`}
                />
            ) : (
                <NoMetric />
            ),
    },
    {
        key: 'storage',
        header: 'Storage',
        className: 'w-[30%]',
        headerClassName: 'w-[30%]',
        cell: node => <NodeStorage node={node} />,
    },
]

/**
 * The fleet's nodes as a titled table: the title takes the first column's
 * label, the other labels sit on the same line (Dashboard board).
 */
const NodesCard = ({ nodes }: { nodes: NodeSummary[] }) => (
    <Card>
        <CardTable
            title='Nodes'
            caption='Nodes and their memory and storage use'
            rows={nodes}
            rowKey={node => node.id}
            columns={columns}
            empty={
                <SimpleEmptyState
                    icon={IconServerBolt}
                    title='No nodes'
                    description='Add a node to start provisioning servers.'
                    action={
                        <Link className={buttonVariants()} to='/admin/nodes'>
                            Add node
                        </Link>
                    }
                />
            }
        />
    </Card>
)

export default NodesCard
