import { ServerQueryParams, useServers } from '@/features/servers/admin/api.ts'
import PowerStateBadge from '@/features/servers/components/PowerStateBadge.tsx'
import ServerImageMark from '@/features/servers/components/ServerImageMark.tsx'
import NewServerButton from '@/features/servers/components/admin/Create/NewServerButton'
import ServerPowerActions from '@/features/servers/components/admin/ServerPowerActions.tsx'
import { lifecycleLabels } from '@/features/servers/lifecycle.ts'
import useDataTable from '@/hooks/use-data-table.ts'
import { Server, ServerLifecycle } from '@/types/server.ts'
import { t } from '@lingui/core/macro'
import { Trans, useLingui } from '@lingui/react/macro'
import { Link, createLazyFileRoute } from '@tanstack/react-router'
import { ColumnDef } from '@tanstack/react-table'

import { Badge } from '@/components/ui/Badge'
import { DataTable } from '@/components/ui/DataTable'
import DataTableColumnHeader from '@/components/ui/DataTable/DataTableColumnHeader.tsx'
import { SimpleEmptyState } from '@/components/ui/EmptyStates'
import Actions, { actionsColumn } from '@/components/ui/Table/Actions.tsx'
import LongText from '@/components/ui/Table/LongText.tsx'
import { Heading } from '@/components/ui/Typography'

/**
 * The lifecycle stage when it is not `ready`, and suspension, as pills; a
 * server with neither reads Ready, quietly. The same cell as the Servers list.
 */
const ServerStatus = ({ server }: { server: Server }) => {
    const { i18n } = useLingui()

    return server.lifecycle === ServerLifecycle.Ready && !server.suspendedAt ? (
        <span className={'text-faint'}>
            <Trans>Ready</Trans>
        </span>
    ) : (
        <span className={'flex items-center gap-1.5'}>
            {server.lifecycle !== ServerLifecycle.Ready && (
                <Badge
                    variant={
                        server.lifecycle.endsWith('_failed') ? 'danger' : 'info'
                    }
                >
                    {i18n._(lifecycleLabels[server.lifecycle])}
                </Badge>
            )}
            {server.suspendedAt && (
                <Badge variant={'warning'}>
                    <Trans>Suspended</Trans>
                </Badge>
            )}
        </span>
    )
}

const ServerName = ({ server }: { server: Server }) => (
    <span className='flex min-w-0 items-center gap-2.5'>
        <ServerImageMark image={server.image} />
        <Link
            className={
                'text-foreground truncate font-medium underline-offset-4 hover:underline'
            }
            to={'/admin/servers/$serverId'}
            params={{ serverId: String(server.id) }}
        >
            <LongText>{server.name}</LongText>
        </Link>
    </span>
)

const columns: ColumnDef<Server>[] = [
    {
        accessorKey: 'name',
        enableHiding: false,
        enableSorting: true,
        header: ({ column }) => (
            <DataTableColumnHeader column={column} title={t`Name`} />
        ),
        meta: {
            skeletonWidth: '5rem',
        },
        cell: ({ row }) => <ServerName server={row.original} />,
    },
    {
        enableSorting: true,
        header: ({ column }) => (
            <DataTableColumnHeader column={column} title={t`Hostname`} />
        ),
        accessorKey: 'hostname',
        meta: {
            skeletonWidth: '4rem',
        },
        cell: ({ row }) => (
            <span className={'text-muted-foreground'}>
                <LongText>{row.original.hostname}</LongText>
            </span>
        ),
    },
    {
        header: () => <Trans>Power</Trans>,
        accessorKey: 'powerState',
        size: 120,
        cell: ({ row }) => (
            <PowerStateBadge
                state={row.original.powerState}
                className={'text-muted-foreground'}
            />
        ),
        meta: {
            skeletonWidth: '4rem',
        },
    },
    {
        id: 'status',
        header: () => <Trans>Status</Trans>,
        size: 126,
        cell: ({ row }) => <ServerStatus server={row.original} />,
        meta: {
            skeletonWidth: '4rem',
        },
    },
    actionsColumn<Server>(({ row }) => (
        <ServerPowerActions server={row.original} />
    )),
]

const NodeServers = () => {
    const { nodeId } = Route.useParams()
    const { queryParams, tableProps } = useDataTable()
    const scopedQueryParams: ServerQueryParams = {
        ...queryParams,
        filters: {
            ...queryParams.filters,
            node_id: Number(nodeId),
        },
    }
    const { data, isPlaceholderData, isError, refetch } =
        useServers(scopedQueryParams)

    const isUnfiltered =
        !tableProps.query && tableProps.columnFilters.length === 0

    // No servers on the node: the empty state is the page (Empty board).
    if (data && data.pagination.total === 0 && isUnfiltered) {
        return (
            <SimpleEmptyState
                page
                illustration={'server'}
                title={t`No servers`}
                description={t`Create a server on this node.`}
                action={<NewServerButton />}
            />
        )
    }

    return (
        <>
            <Heading>
                <Trans>Servers</Trans>
            </Heading>
            <DataTable
                paginated
                searchable
                searchPlaceholder={t`Search servers`}
                toolbar
                data={data}
                columns={columns}
                isPlaceholderData={isPlaceholderData}
                isError={isError}
                onRetry={refetch}
                rightActions={<NewServerButton />}
                mobileRow={row => {
                    const server = row.original

                    return (
                        <div
                            role={'listitem'}
                            className={'flex items-center gap-3 py-3 pr-2 pl-4'}
                        >
                            <div
                                className={'flex min-w-0 flex-1 flex-col gap-1'}
                            >
                                <ServerName server={server} />
                                <span
                                    className={
                                        'text-hint text-muted-foreground truncate'
                                    }
                                >
                                    <LongText>{server.hostname}</LongText>
                                </span>
                                <span
                                    className={
                                        'text-hint text-muted-foreground flex flex-wrap items-center gap-x-3 gap-y-1'
                                    }
                                >
                                    <PowerStateBadge
                                        state={server.powerState}
                                    />
                                    <ServerStatus server={server} />
                                </span>
                            </div>
                            <Actions>
                                <ServerPowerActions server={server} />
                            </Actions>
                        </div>
                    )
                }}
                {...tableProps}
            />
        </>
    )
}

export const Route = createLazyFileRoute('/_app/admin/nodes/$nodeId/servers')({
    component: NodeServers,
})
