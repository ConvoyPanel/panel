import { serverQueries } from '@/features/servers/api.ts'
import PowerStateBadge from '@/features/servers/components/PowerStateBadge.tsx'
import ServerImageMark from '@/features/servers/components/ServerImageMark.tsx'
import useDataTable from '@/hooks/use-data-table.ts'
import { useQuery } from '@tanstack/react-query'
import { Link, createLazyFileRoute } from '@tanstack/react-router'
import { ColumnDef } from '@tanstack/react-table'
import byteSize from 'byte-size'

import { Badge } from '@/components/ui/Badge'
import { DataTable } from '@/components/ui/DataTable'
import { SimpleEmptyState } from '@/components/ui/EmptyStates'
import { Heading } from '@/components/ui/Typography'

type Server = App.Data.Server.ServerData

const formatBytes = (value: number) => {
    const { value: size, unit } = byteSize(value, {
        units: 'iec',
        precision: 0,
    })

    return `${size} ${unit}`
}

/** "2 vCPU · 2 GiB · 20 GiB": what the server was given, in one line. */
const describeSize = (server: Server) =>
    [
        `${server.cpu} vCPU`,
        formatBytes(server.memory),
        formatBytes(server.disk),
    ].join(' · ')

/**
 * The lifecycle stage when it is not `ready`, and suspension, as pills. A
 * server with no condition reads Ready, quietly. Same reading as the admin
 * list (Servers board).
 */
const ServerStatus = ({ server }: { server: Server }) =>
    server.lifecycle === 'ready' && !server.suspendedAt ? (
        <span className='text-faint'>Ready</span>
    ) : (
        <span className='flex items-center gap-1.5'>
            {server.lifecycle !== 'ready' && (
                <Badge
                    variant={
                        server.lifecycle.endsWith('_failed') ? 'danger' : 'info'
                    }
                    className='capitalize'
                >
                    {server.lifecycle.replace(/_/g, ' ')}
                </Badge>
            )}
            {server.suspendedAt && <Badge variant='warning'>Suspended</Badge>}
        </span>
    )

const ServerName = ({ server }: { server: Server }) => (
    <span className='flex min-w-0 items-center gap-2.5'>
        <ServerImageMark image={server.image} />
        <Link
            className='text-foreground truncate font-medium underline-offset-4 hover:underline'
            to='/servers/$serverUuid'
            params={{ serverUuid: server.uuidShort }}
        >
            <bdi>{server.name}</bdi>
        </Link>
    </span>
)

const columns: ColumnDef<Server>[] = [
    {
        header: 'Name',
        accessorKey: 'name',
        meta: { skeletonWidth: '5rem' },
        cell: ({ row }) => <ServerName server={row.original} />,
    },
    {
        header: 'Hostname',
        accessorKey: 'hostname',
        meta: { skeletonWidth: '7rem' },
        cell: ({ row }) => (
            <span className='text-muted-foreground'>
                <bdi>{row.original.hostname}</bdi>
            </span>
        ),
    },
    {
        id: 'size',
        header: 'Size',
        meta: { skeletonWidth: '7rem' },
        cell: ({ row }) => (
            <span className='text-muted-foreground whitespace-nowrap tabular-nums'>
                {describeSize(row.original)}
            </span>
        ),
    },
    {
        header: 'Power',
        accessorKey: 'powerState',
        // The Servers board's 104px column plus the cell's 16px of padding.
        size: 120,
        meta: { skeletonWidth: '4rem' },
        cell: ({ row }) => (
            <PowerStateBadge
                state={row.original.powerState}
                className='text-muted-foreground'
            />
        ),
    },
    {
        id: 'status',
        header: 'Status',
        size: 126,
        meta: { skeletonWidth: '4rem' },
        cell: ({ row }) => <ServerStatus server={row.original} />,
    },
]

const Dashboard = () => {
    // The client endpoint filters on the name alone, so that is the column the
    // search box maps to.
    const { queryParams, tableProps } = useDataTable({ searchKey: 'name' })
    const name = queryParams.filters?.name
    const { data, isPlaceholderData, isError, refetch } = useQuery(
        serverQueries.list({
            page: queryParams.page,
            perPage: queryParams.perPage,
            filter: typeof name === 'string' && name ? { name } : undefined,
        })
    )

    // No servers at all: the empty state is the page, with no title over it
    // (Empty board). A client cannot create one, so there is no next action.
    if (data && data.pagination.total === 0 && !tableProps.query) {
        return (
            <SimpleEmptyState page illustration={'server'} title='No servers' />
        )
    }

    return (
        <>
            <Heading>Servers</Heading>
            <DataTable
                paginated
                searchable
                searchPlaceholder='Search servers'
                toolbar
                data={data}
                columns={columns}
                isPlaceholderData={isPlaceholderData}
                isError={isError}
                onRetry={refetch}
                mobileRow={row => {
                    const server = row.original

                    return (
                        <div
                            role='listitem'
                            className='flex min-w-0 flex-col gap-1 px-4 py-3'
                        >
                            <ServerName server={server} />
                            <span className='text-hint text-muted-foreground truncate'>
                                <bdi>{server.hostname}</bdi>
                            </span>
                            <span className='text-hint text-muted-foreground flex flex-wrap items-center gap-x-3 gap-y-1'>
                                <PowerStateBadge state={server.powerState} />
                                <ServerStatus server={server} />
                                <span className='tabular-nums'>
                                    {describeSize(server)}
                                </span>
                            </span>
                        </div>
                    )
                }}
                {...tableProps}
            />
        </>
    )
}

export const Route = createLazyFileRoute('/_app/_dashboard/')({
    component: Dashboard,
})
