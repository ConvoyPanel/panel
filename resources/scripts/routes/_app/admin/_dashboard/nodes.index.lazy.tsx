import { useNodeTags, useNodes } from '@/features/nodes/api.ts'
import { describeClusterFlag } from '@/features/nodes/cluster-flag-copy.ts'
import NodeMark from '@/features/nodes/components/NodeMark.tsx'
import NodeStatusIndicator from '@/features/nodes/components/NodeStatusIndicator.tsx'
import useNodeDeletion from '@/features/nodes/hooks/use-node-deletion.tsx'
import useClipboard from '@/hooks/use-clipboard.ts'
import useDataTable from '@/hooks/use-data-table.ts'
import { DataTableFilterField } from '@/types/data-table.ts'
import { Node } from '@/types/node.ts'
import { IconAlertTriangle, IconPlus } from '@tabler/icons-react'
import { Link, createLazyFileRoute } from '@tanstack/react-router'
import { ColumnDef } from '@tanstack/react-table'
import byteSize from 'byte-size'

import { Tag } from '@/components/ui/Badge'
import { buttonVariants } from '@/components/ui/Button'
import { DataTable } from '@/components/ui/DataTable'
import {
    DropdownMenuItem,
    DropdownMenuSeparator,
} from '@/components/ui/DropdownMenu'
import { SimpleEmptyState } from '@/components/ui/EmptyStates'
import { LinearProgressBar } from '@/components/ui/Progress'
import Actions, { actionsColumn } from '@/components/ui/Table/Actions.tsx'
import {
    Tooltip,
    TooltipContent,
    TooltipProvider,
    TooltipTrigger,
} from '@/components/ui/Tooltip'
import { Heading } from '@/components/ui/Typography'

const NodeTags = ({ tags }: { tags: string[] }) =>
    tags.length === 0 ? null : (
        <span className='text-muted-foreground flex flex-wrap gap-1'>
            {tags.map(tag => (
                <Tag key={tag}>{tag}</Tag>
            ))}
        </span>
    )

const formatMemory = (value: number) => {
    const { value: size, unit } = byteSize(value, {
        units: 'iec',
        precision: 1,
    })

    return `${size} ${unit}`
}

/**
 * Memory committed to servers against the host's memory. The list carries no
 * live usage, so this is allocation, the figure placement decides on. It can
 * pass 100% on a node that allows overallocation; the bar stops at full and
 * the figures say by how much.
 */
const MemoryAllocation = ({ node }: { node: Node }) => {
    const percent =
        node.memory > 0 ? (node.memoryAllocated / node.memory) * 100 : 0

    return (
        <span className='flex items-center gap-2.5'>
            <LinearProgressBar
                value={Math.min(percent, 100)}
                aria-label={`Memory allocated on ${node.displayName}: ${Math.round(percent)}%`}
                className='w-16 shrink-0'
                // Red once it runs hot, at the dashboard meters' 90%.
                indicatorClassName={
                    percent >= 90 ? 'bg-danger' : 'bg-chart-memory'
                }
            />
            <span className='text-hint text-muted-foreground whitespace-nowrap tabular-nums'>
                <span className='text-foreground'>
                    {formatMemory(node.memoryAllocated)}
                </span>{' '}
                of {formatMemory(node.memory)}
            </span>
        </span>
    )
}

const NodeName = ({ node }: { node: Node }) => (
    <span className='flex min-w-0 items-center gap-2.5'>
        <NodeMark size='md' />
        <Link
            className='text-foreground truncate font-medium underline-offset-4 hover:underline'
            to='/admin/nodes/$nodeId'
            params={{ nodeId: String(node.id) }}
        >
            <bdi>{node.displayName}</bdi>
        </Link>
        {/* The cluster identity tripwire; the node's own page carries the
            confirm action. */}
        {node.clusterFlagReason && (
            <TooltipProvider>
                <Tooltip>
                    <TooltipTrigger className='text-danger-text flex shrink-0 cursor-help'>
                        <IconAlertTriangle className='size-3.5' />
                        <span className='sr-only'>Flagged</span>
                    </TooltipTrigger>
                    <TooltipContent className='max-w-72'>
                        {describeClusterFlag(
                            node.clusterFlagReason,
                            node.clusterFlagProperties
                        )}
                    </TooltipContent>
                </Tooltip>
            </TooltipProvider>
        )}
    </span>
)

const NodesIndex = () => {
    const { copy } = useClipboard()
    const { queryParams, tableProps } = useDataTable()
    const { data, isPlaceholderData, isError, refetch } = useNodes(queryParams)
    const { data: tags } = useNodeTags()
    // Shared with the node's overview, so the two refuse the same way.
    const { confirmAndDelete, dialog: deleteDialog } = useNodeDeletion()

    const tagFilter: DataTableFilterField<Node> = {
        id: 'tags',
        label: 'Tags',
        options: (tags ?? []).map(tag => ({ label: tag, value: tag })),
    }

    const renderActions = (node: Node) => (
        <>
            <DropdownMenuItem asChild>
                <Link
                    to='/admin/nodes/$nodeId/settings'
                    params={{ nodeId: String(node.id) }}
                >
                    Settings
                </Link>
            </DropdownMenuItem>
            <DropdownMenuItem onClick={() => copy(node.id.toString())}>
                Copy ID
            </DropdownMenuItem>
            <DropdownMenuSeparator />
            <DropdownMenuItem
                variant={'destructive'}
                onClick={() => confirmAndDelete(node)}
            >
                Delete
            </DropdownMenuItem>
        </>
    )

    const columns: ColumnDef<Node>[] = [
        {
            header: 'Name',
            accessorKey: 'displayName',
            enableHiding: false,
            meta: {
                skeletonWidth: '5rem',
            },
            cell: ({ row }) => <NodeName node={row.original} />,
        },
        {
            header: 'FQDN',
            accessorKey: 'fqdn',
            meta: {
                skeletonWidth: '7rem',
            },
            cell: ({ row }) => (
                <span className='text-muted-foreground'>
                    {row.original.fqdn}
                </span>
            ),
        },
        {
            id: 'tags',
            header: 'Tags',
            accessorKey: 'tags',
            meta: {
                skeletonWidth: '4rem',
            },
            cell: ({ row }) => <NodeTags tags={row.original.tags} />,
        },
        {
            header: 'Status',
            accessorKey: 'status',
            // The board's 130px column plus the cell's 16px of padding.
            size: 146,
            // Written by `nodes:poll`, so this costs no PVE call per row; see
            // docs/node-status-plan.md.
            meta: {
                skeletonWidth: '4rem',
            },
            cell: ({ row }) => (
                <span className='text-muted-foreground'>
                    <NodeStatusIndicator node={row.original} />
                </span>
            ),
        },
        {
            header: 'Memory',
            accessorKey: 'memory',
            meta: {
                skeletonWidth: '6rem',
            },
            cell: ({ row }) => <MemoryAllocation node={row.original} />,
        },
        actionsColumn<Node>(({ row }) => renderActions(row.original)),
    ]

    const isUnfiltered =
        !tableProps.query && tableProps.columnFilters.length === 0

    const addNode = (
        <Link className={buttonVariants()} to='/admin/nodes/create'>
            <IconPlus className={'size-4'} />
            Add node
        </Link>
    )

    // No nodes at all: the empty state is the page (Empty board).
    if (data && data.pagination.total === 0 && isUnfiltered) {
        return (
            <SimpleEmptyState
                page
                illustration={'node'}
                title='No nodes'
                description='Add a Proxmox host to run servers on.'
                action={addNode}
            />
        )
    }

    return (
        <>
            <Heading>Nodes</Heading>
            <DataTable
                paginated
                searchable
                searchPlaceholder='Search nodes'
                toolbar
                data={data}
                columns={columns}
                filterFields={tags?.length ? [tagFilter] : []}
                isPlaceholderData={isPlaceholderData}
                isError={isError}
                onRetry={refetch}
                mobileRow={row => {
                    const node = row.original

                    return (
                        <div
                            role='listitem'
                            className='flex items-center gap-3 py-3 pr-2 pl-4'
                        >
                            <div className='flex min-w-0 flex-1 flex-col gap-1.5'>
                                <NodeName node={node} />
                                <span className='text-hint text-muted-foreground truncate'>
                                    {node.fqdn}
                                </span>
                                <span className='text-hint text-muted-foreground flex flex-wrap items-center gap-x-3 gap-y-1.5'>
                                    <NodeStatusIndicator node={node} />
                                    <MemoryAllocation node={node} />
                                </span>
                                <NodeTags tags={node.tags} />
                            </div>
                            <Actions>{renderActions(node)}</Actions>
                        </div>
                    )
                }}
                rightActions={addNode}
                {...tableProps}
            />
            {deleteDialog}
        </>
    )
}

export const Route = createLazyFileRoute('/_app/admin/_dashboard/nodes/')({
    component: NodesIndex,
})
