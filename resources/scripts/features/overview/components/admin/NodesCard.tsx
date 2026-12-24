import PageLink from '@/features/auth/components/PageLink.tsx'
import NodeMark from '@/features/nodes/components/NodeMark.tsx'
import { isolate } from '@/utils/bidi.ts'
import { plural, t } from '@lingui/core/macro'
import { Trans } from '@lingui/react/macro'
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
 * the resource's series color until it runs hot. The cell has room for the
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
}) => {
    const used = bytes(usage.used)
    const total = bytes(usage.total)

    return (
        <span
            className={'flex min-w-28 items-center gap-2.5'}
            title={[t`${used} of ${total}`, detail].filter(Boolean).join(', ')}
        >
            <LinearProgressBar
                value={Math.min(usage.percent, 100)}
                aria-label={`${label}: ${Math.round(usage.percent)}%`}
                className={'flex-1'}
                indicatorClassName={meterFill(usage.percent, series)}
            />
            <span
                className={
                    'text-hint w-[34px] shrink-0 text-right tabular-nums'
                }
            >
                {Math.round(usage.percent)}%
            </span>
        </span>
    )
}

/**
 * Every datastore on the node as one figure; the per-store breakdown is on
 * the node's Storages tab. A node with no datastores falls back to the
 * host's root filesystem.
 */
const storageUsage = (resources: NonNullable<NodeSummary['resources']>) => {
    const { storage, disk, datastoreCount, unreadableDatastores } = resources

    if (datastoreCount === 0) {
        return { usage: disk, detail: t`root filesystem, no datastores` }
    }

    const unreadable = num(unreadableDatastores)

    return {
        usage: storage,
        detail:
            unreadableDatastores > 0
                ? plural(datastoreCount, {
                      one: `# datastore, ${unreadable} unreadable`,
                      other: `# datastores, ${unreadable} unreadable`,
                  })
                : plural(datastoreCount, {
                      one: '# datastore',
                      other: '# datastores',
                  }),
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
                <NodeMark />
                {/* The status drops below a name it would otherwise squeeze out. */}
                <span className={'flex min-w-0 flex-wrap items-center gap-x-2'}>
                    <PageLink
                        to={'/admin/nodes/$nodeId'}
                        params={{ nodeId: String(node.id) }}
                        className={
                            'text-foreground truncate font-medium hover:underline hover:underline-offset-4'
                        }
                    >
                        {node.displayName}
                    </PageLink>
                    {/* Only a node in trouble carries a marker. One that
                    hasn't been checked lately has no figures either. */}
                    {node.status === 'unreachable' && (
                        <StatusDot
                            tone={'danger'}
                            strong
                            className={'text-hint'}
                        >
                            <Trans>Unreachable</Trans>
                        </StatusDot>
                    )}
                </span>
            </span>
        ),
    },
    {
        key: 'servers',
        phone: 'labeled',
        header: <Trans>Servers</Trans>,
        className: 'w-20 text-muted-foreground tabular-nums',
        headerClassName: 'w-20',
        cell: node => num(node.servers),
    },
    {
        key: 'memory',
        header: <Trans>Memory in use</Trans>,
        className: 'w-[27.6%]',
        headerClassName: 'w-[27.6%]',
        cell: node => {
            if (!node.resources) {
                // One note for the row rather than a dash in each cell.
                return (
                    <span className={'text-hint text-faint whitespace-nowrap'}>
                        <Trans>Metrics unavailable</Trans>
                    </span>
                )
            }

            const name = isolate(node.displayName)
            const allocated = bytes(node.memory.allocated)

            return (
                <Usage
                    usage={node.resources.memory}
                    label={t`Memory used on ${name}`}
                    series={'bg-chart-memory'}
                    detail={t`${allocated} allocated`}
                />
            )
        },
    },
    {
        key: 'storage',
        header: <Trans>Storage in use</Trans>,
        className: 'w-auto',
        headerClassName: 'w-auto',
        cell: node => {
            if (!node.resources) return null

            const name = isolate(node.displayName)
            const { usage, detail } = storageUsage(node.resources)

            return (
                <Usage
                    usage={usage}
                    label={t`Storage used on ${name}`}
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
            stackOnPhone
            title={t`Nodes`}
            caption={t`Nodes and their memory and storage use`}
            rows={nodes}
            rowKey={node => node.id}
            columns={columns}
            stretch
            empty={
                <SimpleEmptyState
                    permission='anchors.manage'
                    illustration={'none'}
                    icon={IconServer2}
                    title={t`No nodes`}
                    description={t`Add a node to start creating servers.`}
                    action={
                        <Button asChild>
                            <Link to={'/admin/nodes/create'}>
                                <Trans>Add node</Trans>
                            </Link>
                        </Button>
                    }
                />
            }
        />
    </Card>
)

export default NodesCard
