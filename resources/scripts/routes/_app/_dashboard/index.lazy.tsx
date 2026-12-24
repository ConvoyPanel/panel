import { useUser } from '@/features/auth/api.ts'
import BandwidthBadge from '@/features/bandwidth/components/BandwidthBadge.tsx'
import { bandwidthStep } from '@/features/bandwidth/monthly-bandwidth.ts'
import { serverQueries } from '@/features/servers/api.ts'
import PowerStateBadge from '@/features/servers/components/PowerStateBadge.tsx'
import ServerImageMark from '@/features/servers/components/ServerImageMark.tsx'
import ServerMatch from '@/features/servers/components/ServerMatch.tsx'
import { lifecycleLabels } from '@/features/servers/lifecycle.ts'
import useDataTable from '@/hooks/use-data-table.ts'
import { sortToken } from '@/hooks/use-url-sort.ts'
import { t } from '@lingui/core/macro'
import { Trans, useLingui } from '@lingui/react/macro'
import { useQuery } from '@tanstack/react-query'
import { Link, createLazyFileRoute } from '@tanstack/react-router'
import { ColumnDef } from '@tanstack/react-table'
import byteSize from 'byte-size'

import { Badge } from '@/components/ui/Badge'
import { buttonVariants } from '@/components/ui/Button'
import { DataTable } from '@/components/ui/DataTable'
import DataTableColumnHeader from '@/components/ui/DataTable/DataTableColumnHeader.tsx'
import { SimpleEmptyState } from '@/components/ui/EmptyStates'
import LongText from '@/components/ui/Table/LongText.tsx'
import { Heading } from '@/components/ui/Typography'

type Server = App.Data.Server.ServerData

/** Whole sizes stay whole; a 1.5 GiB plan must not read 2 GiB. */
const formatBytes = (value: number) => {
    const { value: size, unit } = byteSize(value, {
        units: 'iec',
        precision: 1,
    })

    // Written the browser's way already: "2.0" here is "2,0" in German.
    return `${size.replace(/\D0$/, '')} ${unit}`
}

/** "2 vCPU · 2 GiB · 20 GiB": what the server was given, in one line. */
const describeSize = (server: Server) =>
    [
        `${server.cpu} vCPU`,
        formatBytes(server.memory),
        formatBytes(server.disk),
    ].join(' · ')

/**
 * The lifecycle stage when it is not `ready`, suspension, a node that doesn't
 * answer, and bandwidth that is running out, as pills. A server with no
 * condition reads Ready, quietly. Same reading as the admin list (Servers board).
 */
const ServerStatus = ({ server }: { server: Server }) => {
    const { i18n } = useLingui()
    const { bandwidthUsage: usage, bandwidthLimit: limit } = server

    return server.lifecycle === 'ready' &&
        !server.suspendedAt &&
        !server.isNodeUnreachable &&
        bandwidthStep(usage, limit) === null ? (
        <span className='text-faint'>
            <Trans>Ready</Trans>
        </span>
    ) : (
        <span className='flex items-center gap-1.5'>
            {server.lifecycle !== 'ready' && (
                <Badge
                    variant={
                        server.lifecycle.endsWith('_failed') ? 'danger' : 'info'
                    }
                >
                    {i18n._(lifecycleLabels[server.lifecycle])}
                </Badge>
            )}
            {server.suspendedAt && (
                <Badge variant='warning'>
                    <Trans>Suspended</Trans>
                </Badge>
            )}
            {server.isNodeUnreachable && !server.suspendedAt && (
                <Badge variant='warning'>
                    <Trans>Node unreachable</Trans>
                </Badge>
            )}
            <BandwidthBadge usage={usage} limit={limit} />
        </span>
    )
}

const ServerName = ({ server }: { server: Server }) => (
    <span className='flex min-w-0 items-center gap-2.5'>
        <ServerImageMark image={server.image} />
        <Link
            className='text-foreground truncate font-medium underline-offset-4 hover:underline'
            to='/servers/$serverUuid'
            params={{ serverUuid: server.uuidShort }}
        >
            <LongText>{server.name}</LongText>
        </Link>
        <ServerMatch match={server.match ?? null} />
    </span>
)

const columns: ColumnDef<Server>[] = [
    {
        enableSorting: true,
        header: ({ column }) => (
            <DataTableColumnHeader column={column} title={t`Name`} />
        ),
        accessorKey: 'name',
        meta: { skeletonWidth: '5rem' },
        cell: ({ row }) => <ServerName server={row.original} />,
    },
    {
        header: () => <Trans>Address</Trans>,
        accessorKey: 'address',
        meta: { skeletonWidth: '7rem' },
        cell: ({ row }) => (
            <span className='text-muted-foreground tabular-nums'>
                {row.original.address}
            </span>
        ),
    },
    {
        id: 'size',
        header: () => <Trans>Size</Trans>,
        meta: { skeletonWidth: '7rem' },
        cell: ({ row }) => (
            <span className='text-muted-foreground whitespace-nowrap tabular-nums'>
                {describeSize(row.original)}
            </span>
        ),
    },
    {
        header: () => <Trans>Power</Trans>,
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
        header: () => <Trans>Status</Trans>,
        size: 126,
        meta: { skeletonWidth: '4rem' },
        cell: ({ row }) => <ServerStatus server={row.original} />,
    },
]

const Dashboard = () => {
    const { t } = useLingui()
    const { data: user } = useUser()
    const isAdmin = (user?.adminPermissions?.length ?? 0) > 0
    const { queryParams, tableProps } = useDataTable()
    const search = queryParams.filters?.['*']
    const { data, isPlaceholderData, isError, refetch } = useQuery(
        serverQueries.list({
            page: queryParams.page,
            perPage: queryParams.perPage,
            filter:
                typeof search === 'string' && search
                    ? { '*': search }
                    : undefined,
            sort: sortToken(tableProps.sorting),
        })
    )

    // No servers at all: the empty state is the page, with no title over it
    // (Empty board). A client cannot create one, but can get ready for it. An
    // admin can go and create one.
    if (data && data.pagination.total === 0 && !tableProps.query) {
        return (
            <SimpleEmptyState
                page
                illustration={'server'}
                title={t`No servers`}
                description={
                    isAdmin
                        ? undefined
                        : t`Your provider creates your servers. An SSH key you add now can be used when you install one.`
                }
                action={
                    isAdmin ? (
                        <Link
                            to='/admin'
                            className={buttonVariants({ variant: 'outline' })}
                        >
                            <Trans>Open admin console</Trans>
                        </Link>
                    ) : (
                        <Link
                            to='/account/security'
                            className={buttonVariants({ variant: 'outline' })}
                        >
                            <Trans>Add an SSH key</Trans>
                        </Link>
                    )
                }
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
                mobileRow={row => {
                    const server = row.original

                    return (
                        <div
                            role='listitem'
                            className='flex min-w-0 flex-col gap-1 px-4 py-3'
                        >
                            <ServerName server={server} />
                            {server.address && (
                                <span className='text-hint text-muted-foreground truncate tabular-nums'>
                                    {server.address}
                                </span>
                            )}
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
