import { ServerQueryParams, useServers } from '@/features/servers/admin/api.ts'
import ServerImageMark from '@/features/servers/components/ServerImageMark.tsx'
import ServerStatus from '@/features/servers/components/ServerStatus.tsx'
import useNewServer from '@/features/servers/components/admin/Create/use-new-server.tsx'
import ServerPowerActions from '@/features/servers/components/admin/ServerPowerActions.tsx'
import useDataTable from '@/hooks/use-data-table.ts'
import { Server } from '@/types/server.ts'
import { t } from '@lingui/core/macro'
import { Trans } from '@lingui/react/macro'
import { Link, createLazyFileRoute } from '@tanstack/react-router'
import { ColumnDef } from '@tanstack/react-table'

import { DataTable } from '@/components/ui/DataTable'
import DataTableColumnHeader from '@/components/ui/DataTable/DataTableColumnHeader.tsx'
import ListPage from '@/components/ui/ListPage'
import Actions, { actionsColumn } from '@/components/ui/Table/Actions.tsx'
import LongText from '@/components/ui/Table/LongText.tsx'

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
        id: 'status',
        header: () => <Trans>Status</Trans>,
        size: 116,
        cell: ({ row }) => <ServerStatus server={row.original} />,
        meta: {
            skeletonWidth: '4rem',
        },
    },
    actionsColumn<Server>(
        ({ row }) => <ServerPowerActions server={row.original} />,
        { permission: 'servers.power' }
    ),
]

const NodeServers = () => {
    const { newServerButton, newServerDialog } = useNewServer()
    const { nodeId } = Route.useParams()
    const { queryParams, tableProps, isUnfiltered } = useDataTable()
    const scopedQueryParams: ServerQueryParams = {
        ...queryParams,
        filters: {
            ...queryParams.filters,
            node_id: Number(nodeId),
        },
    }
    const { data, isPlaceholderData, isError, refetch } =
        useServers(scopedQueryParams)

    return (
        <ListPage
            title={<Trans>Servers</Trans>}
            count={
                isUnfiltered && !isPlaceholderData
                    ? data?.pagination.total
                    : undefined
            }
            isLoading={!data && !isError}
            empty={{
                illustration: 'server',
                permission: 'servers.manage',
                title: t`No servers`,
                description: t`Create a server on this node.`,
                action: newServerButton,
            }}
            dialogs={newServerDialog}
        >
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
                rightActions={newServerButton}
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
                                    <ServerStatus server={server} />
                                </span>
                            </div>
                            <Actions permission='servers.power'>
                                <ServerPowerActions server={server} />
                            </Actions>
                        </div>
                    )
                }}
                {...tableProps}
            />
        </ListPage>
    )
}

export const Route = createLazyFileRoute('/_app/admin/nodes/$nodeId/servers')({
    component: NodeServers,
})
