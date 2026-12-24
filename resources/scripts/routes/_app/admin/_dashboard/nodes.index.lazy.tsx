import Can from '@/features/auth/components/Can.tsx'
import {
    useNodeTags,
    useNodeUpdateCounts,
    useNodes,
} from '@/features/nodes/api.ts'
import { describeClusterFlag } from '@/features/nodes/cluster-flag-copy.ts'
import NodeMark from '@/features/nodes/components/NodeMark.tsx'
import NodeStatusIndicator from '@/features/nodes/components/NodeStatusIndicator.tsx'
import {
    NodeUpdateButton,
    NodeUpdatesDialog,
    NodeVersions,
    versionsAsOf,
} from '@/features/nodes/components/NodeVersions.tsx'
import useNodeDeletion from '@/features/nodes/hooks/use-node-deletion.tsx'
import useClipboard from '@/hooks/use-clipboard.ts'
import useDataTable from '@/hooks/use-data-table.ts'
import { DataTableFilterField } from '@/types/data-table.ts'
import { Node } from '@/types/node.ts'
import { cn } from '@/utils'
import { isolate } from '@/utils/bidi.ts'
import { Trans, useLingui } from '@lingui/react/macro'
import { useMediaQuery } from '@mantine/hooks'
import { IconAlertTriangle, IconPlus } from '@tabler/icons-react'
import { Link, createLazyFileRoute } from '@tanstack/react-router'
import { ColumnDef } from '@tanstack/react-table'
import byteSize from 'byte-size'
import { useState } from 'react'

import { Badge, Tag } from '@/components/ui/Badge'
import { buttonVariants } from '@/components/ui/Button'
import { DataTable } from '@/components/ui/DataTable'
import DataTableColumnHeader from '@/components/ui/DataTable/DataTableColumnHeader.tsx'
import {
    DropdownMenuItem,
    DropdownMenuSeparator,
} from '@/components/ui/DropdownMenu'
import ListPage from '@/components/ui/ListPage'
import { LinearProgressBar } from '@/components/ui/Progress'
import Actions, { actionsColumn } from '@/components/ui/Table/Actions.tsx'
import LongText from '@/components/ui/Table/LongText.tsx'
import {
    Tooltip,
    TooltipContent,
    TooltipProvider,
    TooltipTrigger,
} from '@/components/ui/Tooltip'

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

const memoryPercent = (node: Node) =>
    node.memory > 0 ? (node.memoryAllocated / node.memory) * 100 : 0

/**
 * Memory allocated to servers against the host's memory. The list carries no
 * live usage, so this is allocation, the figure placement decides on. It can
 * pass 100% on a node that allows overallocation; the bar stops at full and
 * the figures say by how much.
 */
const MemoryAllocation = ({ node }: { node: Node }) => {
    const { t } = useLingui()
    const percent = memoryPercent(node)
    const name = isolate(node.displayName)
    const rounded = Math.round(percent)
    const allocated = formatMemory(node.memoryAllocated)
    const total = formatMemory(node.memory)

    return (
        <span className='flex items-center gap-2.5'>
            <LinearProgressBar
                value={Math.min(percent, 100)}
                aria-label={t`Memory allocated on ${name}: ${rounded}%`}
                className='w-16 shrink-0'
                // Red once it runs hot, at the dashboard meters' 90%.
                indicatorClassName={
                    percent >= 90 ? 'bg-danger' : 'bg-chart-memory'
                }
            />
            <span className='text-hint text-muted-foreground whitespace-nowrap tabular-nums'>
                <Trans>
                    <span className='text-foreground'>{allocated}</span> of{' '}
                    {total}
                </Trans>
            </span>
        </span>
    )
}

const NodeName = ({ node, className }: { node: Node; className?: string }) => (
    <>
        <Link
            className={cn(
                'text-foreground truncate font-medium underline-offset-4 hover:underline',
                className
            )}
            to='/admin/nodes/$nodeId'
            params={{ nodeId: String(node.id) }}
        >
            <LongText>{node.displayName}</LongText>
        </Link>
        {/* The cluster identity tripwire; the node's own page carries the
            confirm action. */}
        {node.clusterFlagReason && (
            <TooltipProvider>
                <Tooltip>
                    <TooltipTrigger className='text-danger-text flex shrink-0 cursor-help'>
                        <IconAlertTriangle className='size-3.5' />
                        <span className='sr-only'>
                            <Trans>Flagged</Trans>
                        </span>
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
    </>
)

/** A node that is being emptied, or kept free for something. */
const NotTakingServers = ({
    node,
    className,
}: {
    node: Node
    className?: string
}) =>
    node.isAcceptingServers ? null : (
        <Badge variant={'secondary'} className={cn('shrink-0', className)}>
            <Trans>Not taking servers</Trans>
        </Badge>
    )

const NodesIndex = () => {
    const { t } = useLingui()
    const { copy } = useClipboard()
    const { queryParams, tableProps, isUnfiltered } = useDataTable({
        urlFilters: ['updates', 'tags'],
    })
    const { data, isPlaceholderData, isError, refetch } = useNodes(queryParams)
    const { data: tags } = useNodeTags()
    const { data: updateCounts } = useNodeUpdateCounts()
    const [updating, setUpdating] = useState<Node | null>(null)
    const [isUpdateOpen, setIsUpdateOpen] = useState(false)
    // Shared with the node's overview, so the two refuse the same way.
    const { confirmAndDelete, dialog: deleteDialog } = useNodeDeletion()

    const tagFilter: DataTableFilterField<Node> = {
        id: 'tags',
        label: t`Tags`,
        options: (tags ?? []).map(tag => ({ label: tag, value: tag })),
    }
    const updateFilter: DataTableFilterField<Node> = {
        id: 'updates',
        label: t`Updates`,
        options: [
            { label: 'Anchor', value: 'anchor', count: updateCounts?.anchor },
            {
                label: t`Anchor security`,
                value: 'anchor_security',
                count: updateCounts?.anchor_security,
            },
            {
                label: 'Proxmox VE',
                value: 'proxmox',
                count: updateCounts?.proxmox,
            },
            { label: t`Kernel`, value: 'kernel', count: updateCounts?.kernel },
            { label: 'QEMU', value: 'qemu', count: updateCounts?.qemu },
        ],
    }
    const hasUpdates =
        !!updateCounts && Object.values(updateCounts).some(count => count > 0)
    const isFilteredByUpdates = tableProps.columnFilters.some(
        filter => filter.id === updateFilter.id
    )

    // On a tablet the status and the versions matter more than what these say.
    const isWide = useMediaQuery('(min-width: 1200px)', true, {
        getInitialValueInEffect: false,
    })
    const isMedium = useMediaQuery('(min-width: 1000px)', true, {
        getInitialValueInEffect: false,
    })

    const renderActions = (node: Node) => (
        <>
            <DropdownMenuItem asChild>
                <Link
                    to='/admin/nodes/$nodeId/settings'
                    params={{ nodeId: String(node.id) }}
                >
                    <Trans>Settings</Trans>
                </Link>
            </DropdownMenuItem>
            <DropdownMenuItem onClick={() => copy(node.id.toString())}>
                <Trans>Copy ID</Trans>
            </DropdownMenuItem>
            <Can permission='nodes.manage'>
                <DropdownMenuSeparator />
                <DropdownMenuItem
                    variant={'destructive'}
                    onClick={() => confirmAndDelete(node)}
                >
                    <Trans>Delete</Trans>
                </DropdownMenuItem>
            </Can>
        </>
    )

    const columns: ColumnDef<Node>[] = [
        {
            enableSorting: true,
            header: ({ column }) => (
                <DataTableColumnHeader column={column} title={t`Name`} />
            ),
            accessorKey: 'displayName',
            enableHiding: false,
            meta: {
                skeletonWidth: '5rem',
            },
            cell: ({ row }) => (
                // Cut, so a long name doesn't push the versions' marks out of view.
                <span className='flex max-w-24 min-w-0 items-center gap-2.5 min-[820px]:max-w-32 min-[900px]:max-w-52 min-[1000px]:max-w-40 min-[1200px]:max-w-64'>
                    <NodeMark size='md' />
                    {/* The badge goes under a name it doesn't fit beside. */}
                    <span className='flex min-w-0 flex-wrap items-center gap-x-2.5 gap-y-0.5'>
                        <span className='flex max-w-full min-w-0 items-center gap-1.5'>
                            <NodeName node={row.original} />
                        </span>
                        <NotTakingServers node={row.original} />
                    </span>
                </span>
            ),
        },
        {
            enableSorting: true,
            header: ({ column }) => (
                <DataTableColumnHeader column={column} title={t`Address`} />
            ),
            accessorKey: 'fqdn',
            meta: {
                skeletonWidth: '7rem',
            },
            cell: ({ row }) => (
                <span className='text-muted-foreground'>
                    <LongText>{row.original.fqdn}</LongText>
                </span>
            ),
        },
        {
            id: 'tags',
            header: () => <Trans>Tags</Trans>,
            accessorKey: 'tags',
            meta: {
                skeletonWidth: '4rem',
            },
            cell: ({ row }) => <NodeTags tags={row.original.tags} />,
        },
        {
            enableSorting: true,
            header: ({ column }) => (
                <DataTableColumnHeader column={column} title={t`Status`} />
            ),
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
                    <NodeStatusIndicator node={row.original} stacked />
                </span>
            ),
        },
        {
            // Named for its filter, which has to match a column.
            id: 'updates',
            header: () => <Trans>Version</Trans>,
            meta: {
                skeletonWidth: '7rem',
            },
            cell: ({ row }) => <NodeVersions node={row.original} />,
        },
        {
            enableSorting: true,
            header: ({ column }) => (
                <DataTableColumnHeader column={column} title={t`Memory`} />
            ),
            accessorKey: 'memory',
            meta: {
                skeletonWidth: '6rem',
            },
            cell: ({ row }) => <MemoryAllocation node={row.original} />,
        },
        actionsColumn<Node>(({ row }) => renderActions(row.original)),
    ]

    const addNode = (
        <Can permission='anchors.manage'>
            <Link className={buttonVariants()} to='/admin/nodes/create'>
                <IconPlus className={'size-4'} />
                <Trans>Add node</Trans>
            </Link>
        </Can>
    )

    return (
        <ListPage
            title={<Trans>Nodes</Trans>}
            count={
                isUnfiltered && !isPlaceholderData
                    ? data?.pagination.total
                    : undefined
            }
            isLoading={!data && !isError}
            empty={{
                illustration: 'node',
                title: t`No nodes`,
                description: t`Add a Proxmox host to run servers on.`,
                action: addNode,
                permission: 'anchors.manage',
            }}
            dialogs={
                <>
                    {' '}
                    <NodeUpdatesDialog
                        node={updating}
                        open={isUpdateOpen}
                        onClose={() => setIsUpdateOpen(false)}
                    />
                    {deleteDialog}
                </>
            }
        >
            <DataTable
                paginated
                searchable
                searchPlaceholder={t`Search nodes`}
                toolbar
                data={data}
                columns={columns}
                filterFields={[
                    ...(tags?.length ? [tagFilter] : []),
                    ...(hasUpdates || isFilteredByUpdates
                        ? [updateFilter]
                        : []),
                ]}
                isPlaceholderData={isPlaceholderData}
                isError={isError}
                onRetry={refetch}
                mobileRow={row => {
                    const node = row.original
                    const memory = Math.round(memoryPercent(node))

                    return (
                        <div
                            role='listitem'
                            className='text-hint text-muted-foreground flex flex-col px-4 py-3 tabular-nums'
                        >
                            <div className='flex h-7 items-center gap-1'>
                                <span className='flex min-w-0 flex-1 items-center gap-1.5'>
                                    <NodeName
                                        node={node}
                                        className='text-[15px]'
                                    />
                                </span>
                                <NodeUpdateButton
                                    node={node}
                                    onClick={() => {
                                        setUpdating(node)
                                        setIsUpdateOpen(true)
                                    }}
                                />
                                <Actions>{renderActions(node)}</Actions>
                            </div>
                            <div className='flex flex-wrap items-center gap-1'>
                                <NodeStatusIndicator node={node} />
                                <span aria-hidden>·</span>
                                <span>
                                    <Trans>{memory}% memory</Trans>
                                </span>
                                {/* Not beside the name, which it would cut off. */}
                                <NotTakingServers
                                    node={node}
                                    className='ml-1'
                                />
                            </div>
                            <div className='truncate'>
                                {[
                                    node.pveVersion &&
                                        `Proxmox VE ${node.pveVersion}`,
                                    node.agentVersion &&
                                        `Anchor ${node.agentVersion}`,
                                ]
                                    .filter(Boolean)
                                    .join(' · ')}
                            </div>
                            <div className='text-faint empty:hidden'>
                                {versionsAsOf(node)}
                            </div>
                        </div>
                    )
                }}
                rightActions={addNode}
                mobileAction={
                    <Can permission='anchors.manage'>
                        <Link
                            className={buttonVariants({ size: 'icon' })}
                            to='/admin/nodes/create'
                            aria-label={t`Add node`}
                        >
                            <IconPlus className={'size-4'} />
                        </Link>
                    </Can>
                }
                {...tableProps}
                columnVisibility={{
                    ...tableProps.columnVisibility,
                    fqdn: isWide,
                    tags: isWide,
                    memory: isMedium,
                }}
            />
        </ListPage>
    )
}

export const Route = createLazyFileRoute('/_app/admin/_dashboard/nodes/')({
    component: NodesIndex,
})
