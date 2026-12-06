import { useServers } from '@/features/servers/admin/api.ts'
import PowerStateBadge from '@/features/servers/components/PowerStateBadge.tsx'
import ServerBulkPowerActions from '@/features/servers/components/admin/ServerBulkPowerActions.tsx'
import ServerPowerActions from '@/features/servers/components/admin/ServerPowerActions.tsx'
import useDataTable from '@/hooks/use-data-table.ts'
import { DataTableFilterField } from '@/types/data-table.ts'
import { Server, ServerLifecycle } from '@/types/server.ts'
import { cn } from '@/utils'
import { IconAlertTriangle, IconPlus, IconServer } from '@tabler/icons-react'
import { Link, createLazyFileRoute } from '@tanstack/react-router'
import { ColumnDef } from '@tanstack/react-table'

import { Badge } from '@/components/ui/Badge'
import { buttonVariants } from '@/components/ui/Button'
import { Checkbox } from '@/components/ui/Checkbox'
import { DataTable } from '@/components/ui/DataTable'
import DataTableColumnHeader from '@/components/ui/DataTable/DataTableColumnHeader.tsx'
import { SimpleEmptyState } from '@/components/ui/EmptyStates'
import {
    Item,
    ItemActions,
    ItemContent,
    ItemDescription,
    ItemMedia,
    ItemTitle,
} from '@/components/ui/Item'
import Actions, { actionsColumn } from '@/components/ui/Table/Actions.tsx'
import {
    Tooltip,
    TooltipContent,
    TooltipProvider,
    TooltipTrigger,
} from '@/components/ui/Tooltip'
import { Heading } from '@/components/ui/Typography'

/** The admin dashboard's "Needs attention" links open the list on one of these. */
const STATUS_FILTER: DataTableFilterField<Server> = {
    id: 'status',
    label: 'Status',
    options: [
        { label: 'Failed', value: 'failed' },
        { label: 'Flagged', value: 'flagged' },
        { label: 'Suspended', value: 'suspended' },
        { label: 'Backup failed', value: 'backup_failed' },
    ],
}

/**
 * The lifecycle stage when it is not `ready`, and suspension, which is tracked
 * apart from both lifecycle and power state. Same badges as the client's
 * server list.
 */
// Conditions are pills: a failure in red, work in progress in blue, a
// suspension in amber (Servers board).
const StatusBadges = ({ server }: { server: Server }) => (
    <>
        {server.lifecycle !== ServerLifecycle.Ready && (
            <Badge
                variant={
                    server.lifecycle.endsWith('_failed') ? 'danger' : 'info'
                }
                className='shrink-0 capitalize'
            >
                {server.lifecycle.replace(/_/g, ' ')}
            </Badge>
        )}
        {server.suspendedAt && (
            <Badge variant='warning' className='shrink-0'>
                Suspended
            </Badge>
        )}
    </>
)

const ServersIndex = () => {
    const { queryParams, tableProps } = useDataTable({
        urlFilters: [STATUS_FILTER.id],
    })
    const { data, isPlaceholderData, isError, refetch } =
        useServers(queryParams)

    const columns: ColumnDef<Server>[] = [
        {
            accessorKey: 'name',
            enableHiding: false,
            enableSorting: true,
            header: ({ column }) => (
                <DataTableColumnHeader column={column} title='Name' />
            ),
            meta: {
                skeletonWidth: '5rem',
            },
            cell: ({ cell }) => (
                <span className='flex items-center gap-1.5'>
                    <Link
                        className={cn(
                            buttonVariants({ variant: 'link' }),
                            'px-0'
                        )}
                        to={`/admin/servers/${cell.row.original.id}` as string}
                    >
                        {cell.getValue<string>()}
                    </Link>
                    {cell.row.original.flaggedAt && (
                        <TooltipProvider>
                            <Tooltip>
                                <TooltipTrigger asChild>
                                    <IconAlertTriangle className='text-destructive size-4 shrink-0' />
                                </TooltipTrigger>
                                <TooltipContent className='max-w-72'>
                                    {cell.row.original.flagReason ??
                                        'Flagged for review.'}
                                </TooltipContent>
                            </Tooltip>
                        </TooltipProvider>
                    )}
                </span>
            ),
        },
        {
            header: 'Hostname',
            accessorKey: 'hostname',
            meta: {
                skeletonWidth: '4rem',
            },
        },
        {
            header: 'Power',
            accessorKey: 'powerState',
            cell: ({ row }) => (
                <PowerStateBadge state={row.original.powerState} />
            ),
            meta: {
                skeletonWidth: '4rem',
            },
        },
        {
            id: STATUS_FILTER.id,
            header: 'Status',
            cell: ({ row }) =>
                row.original.lifecycle === ServerLifecycle.Ready &&
                !row.original.suspendedAt ? (
                    <span className='text-muted-foreground'>—</span>
                ) : (
                    <span className='flex items-center gap-1.5'>
                        <StatusBadges server={row.original} />
                    </span>
                ),
            meta: {
                skeletonWidth: '4rem',
            },
        },
        actionsColumn<Server>(({ row }) => (
            <ServerPowerActions server={row.original} />
        )),
    ]

    return (
        <>
            <Heading>Servers</Heading>
            <DataTable
                paginated
                searchable
                toolbar
                filterFields={[STATUS_FILTER]}
                enableRowSelection
                data={data}
                columns={columns}
                isPlaceholderData={isPlaceholderData}
                isError={isError}
                onRetry={refetch}
                bulkActions={servers => (
                    <ServerBulkPowerActions servers={servers} />
                )}
                rightActions={
                    <Link
                        className={buttonVariants()}
                        to='/admin/servers/create'
                    >
                        <IconPlus className={'size-4'} />
                        Add server
                    </Link>
                }
                emptyState={
                    <SimpleEmptyState
                        icon={IconServer}
                        title={'No servers'}
                        description={
                            'Servers you provision across your nodes appear here.'
                        }
                        action={
                            <Link
                                className={buttonVariants()}
                                to='/admin/servers/create'
                            >
                                <IconPlus className={'size-4'} />
                                Add server
                            </Link>
                        }
                    />
                }
                mobileRow={row => {
                    const server = row.original

                    return (
                        <Item variant={'muted'} size={'sm'}>
                            {/* The desktop table selects via its own checkbox
                                column, which mobile does not render — carry one
                                here so bulk power actions stay reachable. */}
                            <ItemMedia>
                                <Checkbox
                                    checked={row.getIsSelected()}
                                    onCheckedChange={value =>
                                        row.toggleSelected(!!value)
                                    }
                                    aria-label={`Select ${server.name}`}
                                />
                            </ItemMedia>
                            <ItemContent className={'min-w-0'}>
                                <ItemTitle className={'w-full min-w-0'}>
                                    {/* buttonVariants is inline-flex shrink-0, so
                                        `truncate` on the link itself neither shrinks
                                        nor ellipsises — the text has to truncate in
                                        an inner span. */}
                                    <Link
                                        className={cn(
                                            buttonVariants({ variant: 'link' }),
                                            'h-auto max-w-full min-w-0 shrink p-0'
                                        )}
                                        to={
                                            `/admin/servers/${server.id}` as string
                                        }
                                    >
                                        <span className={'truncate'}>
                                            {server.name}
                                        </span>
                                    </Link>
                                    <PowerStateBadge
                                        state={server.powerState}
                                    />
                                    <StatusBadges server={server} />
                                </ItemTitle>
                                <ItemDescription
                                    className={'block truncate text-nowrap'}
                                >
                                    {server.hostname}
                                </ItemDescription>
                            </ItemContent>
                            <ItemActions>
                                <Actions>
                                    <ServerPowerActions server={server} />
                                </Actions>
                            </ItemActions>
                        </Item>
                    )
                }}
                {...tableProps}
            />
        </>
    )
}

export const Route = createLazyFileRoute('/_app/admin/_dashboard/servers/')({
    component: ServersIndex,
})
