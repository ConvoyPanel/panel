import { IconServer2 } from '@tabler/icons-react'
import { Link } from '@tanstack/react-router'

import { Button } from '@/components/ui/Button'
import { Card } from '@/components/ui/Card'
import { CardTable, CardTableColumn } from '@/components/ui/CardTable'
import { SimpleEmptyState } from '@/components/ui/EmptyStates'
import { LinearProgressBar } from '@/components/ui/Progress'
import { StatusDot } from '@/components/ui/Status'

import { bytes, meterFill, num } from './overview-helpers'

type NodeSummary = App.Data.Admin.Overview.NodeSummaryData
type ResourceUsage = App.Data.Admin.Overview.ResourceUsageData

/**
 * A meter and its percentage on one line (Dashboard board, Nodes card), in
 * the resource's series colour until it runs hot. The cell has room for the
 * bar and the percentage, not for "5.1 GiB of 8 GiB" as well, so the exact
 * figures are in the tooltip.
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
}) => (
    <span
        className={'flex min-w-28 items-center gap-2.5'}
        title={[`${bytes(usage.used)} of ${bytes(usage.total)}`, detail]
            .filter(Boolean)
            .join(', ')}
    >
        <LinearProgressBar
            value={Math.min(usage.percent, 100)}
            aria-label={`${label}: ${Math.round(usage.percent)}%`}
            className={'flex-1'}
            indicatorClassName={meterFill(usage.percent, series)}
        />
        <span className={'text-hint w-[34px] shrink-0 text-right tabular-nums'}>
            {Math.round(usage.percent)}%
        </span>
    </span>
)

/**
 * Every datastore on the node as one figure; the per-store breakdown is on
 * the node's Storages tab. A node with no datastores falls back to the
 * host's root filesystem.
 */
const storageUsage = (resources: NonNullable<NodeSummary['resources']>) => {
    const { storage, disk, datastoreCount, unreadableDatastores } = resources

    if (datastoreCount === 0) {
        return { usage: disk, detail: 'root filesystem, no datastores' }
    }

    return {
        usage: storage,
        detail:
            `${num(datastoreCount)} ${datastoreCount === 1 ? 'datastore' : 'datastores'}` +
            (unreadableDatastores > 0
                ? `, ${num(unreadableDatastores)} unreadable`
                : ''),
    }
}

const columns: CardTableColumn<NodeSummary>[] = [
    {
        key: 'node',
        // The board's 1.1fr / 64px / 1fr / 1fr, as shares of the table.
        // Storage is `w-auto` rather than the default `w-full` so these
        // shares hold and it takes what is left. Beside another card, `max-w-0`
        // stops a long name widening the column: the name truncates instead.
        // On its own (phone) the table scrolls and the name shows in full.
        className: 'w-[31.3%] @4xl:max-w-0',
        headerClassName: 'w-[31.3%]',
        cell: node => (
            <span className={'flex min-w-0 items-center gap-2'}>
                <span
                    aria-hidden
                    className={
                        'bg-hover text-muted-foreground grid size-5 shrink-0 place-items-center rounded-[5px]'
                    }
                >
                    <IconServer2 className={'size-[13px]'} stroke={1.75} />
                </span>
                <Link
                    to={'/admin/nodes/$nodeId'}
                    params={{ nodeId: String(node.id) }}
                    className={
                        'text-foreground truncate font-medium hover:underline hover:underline-offset-4'
                    }
                >
                    {node.displayName}
                </Link>
                {/* Only a node in trouble carries a marker. One that hasn't
                    been checked yet shows "Metrics unavailable" instead. */}
                {node.status === 'unreachable' && (
                    <StatusDot tone={'danger'} strong className={'text-hint'}>
                        Unreachable
                    </StatusDot>
                )}
            </span>
        ),
    },
    {
        key: 'servers',
        header: 'Servers',
        className: 'w-20 text-muted-foreground tabular-nums',
        headerClassName: 'w-20',
        cell: node => num(node.servers),
    },
    {
        key: 'memory',
        header: 'Memory',
        className: 'w-[27.6%]',
        headerClassName: 'w-[27.6%]',
        cell: node =>
            node.resources ? (
                <Usage
                    usage={node.resources.memory}
                    label={`Memory used on ${node.displayName}`}
                    series={'bg-chart-memory'}
                    detail={`${bytes(node.memory.allocated)} allocated`}
                />
            ) : (
                // One note for the row rather than a dash in each cell.
                <span className={'text-hint text-faint whitespace-nowrap'}>
                    Metrics unavailable
                </span>
            ),
    },
    {
        key: 'storage',
        header: 'Storage',
        className: 'w-auto',
        headerClassName: 'w-auto',
        cell: node => {
            if (!node.resources) return null

            const { usage, detail } = storageUsage(node.resources)

            return (
                <Usage
                    usage={usage}
                    label={`Storage used on ${node.displayName}`}
                    series={'bg-chart-disk'}
                    detail={detail}
                />
            )
        },
    },
]

/**
 * The fleet's nodes as a titled table: the title takes the first column's
 * label, the other labels sit on the same line (Dashboard board). Its rows
 * share out the height of the card beside it.
 */
const NodesCard = ({ nodes }: { nodes: NodeSummary[] }) => (
    <Card>
        <CardTable
            title={'Nodes'}
            caption={'Nodes and their memory and storage use'}
            rows={nodes}
            rowKey={node => node.id}
            columns={columns}
            stretch
            empty={
                <SimpleEmptyState
                    illustration={'none'}
                    icon={IconServer2}
                    title={'No nodes'}
                    description={'Enroll a node to start creating servers.'}
                    action={
                        <Button asChild>
                            <Link to={'/admin/nodes/create'}>
                                Enroll a node
                            </Link>
                        </Button>
                    }
                />
            }
        />
    </Card>
)

export default NodesCard
