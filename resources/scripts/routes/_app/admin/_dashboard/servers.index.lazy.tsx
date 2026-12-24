import { useUser } from '@/features/auth/api.ts'
import useAdminPermission from '@/features/auth/use-admin-permission.ts'
import BandwidthBadge from '@/features/bandwidth/components/BandwidthBadge.tsx'
import { bandwidthStep } from '@/features/bandwidth/monthly-bandwidth.ts'
import { nodeQueries } from '@/features/nodes/api.ts'
import { overviewQueries } from '@/features/overview/api.ts'
import {
    type ServerQueryParams,
    getAllServers,
    listRefetchInterval,
    useServerTags,
    useServers,
} from '@/features/servers/admin/api.ts'
import PowerStateBadge from '@/features/servers/components/PowerStateBadge.tsx'
import ServerImageMark from '@/features/servers/components/ServerImageMark.tsx'
import ServerMatch from '@/features/servers/components/ServerMatch.tsx'
import NewServerButton from '@/features/servers/components/admin/Create/NewServerButton'
import ServerBulkPowerActions from '@/features/servers/components/admin/ServerBulkPowerActions.tsx'
import ServerBulkTags from '@/features/servers/components/admin/ServerBulkTags.tsx'
import ServerPowerActions from '@/features/servers/components/admin/ServerPowerActions.tsx'
import MigrateServersDialog from '@/features/servers/components/admin/migration/MigrateServersDialog.tsx'
import useServerDeletion from '@/features/servers/components/admin/use-server-deletion.tsx'
import { describeServerFlag } from '@/features/servers/flag-copy.ts'
import ImportServerButton from '@/features/servers/import/components/ImportServerButton.tsx'
import { lifecycleLabels } from '@/features/servers/lifecycle.ts'
import useDataTable from '@/hooks/use-data-table.ts'
import { DataTableFilterField } from '@/types/data-table.ts'
import { Server, ServerLifecycle } from '@/types/server.ts'
import { isolate } from '@/utils/bidi.ts'
import type { QueryBuilderParams } from '@/utils/http.ts'
import { i18n } from '@lingui/core'
import { msg, t } from '@lingui/core/macro'
import { Trans, useLingui } from '@lingui/react/macro'
import { IconAlertTriangle } from '@tabler/icons-react'
import { useQuery } from '@tanstack/react-query'
import { Link, createLazyFileRoute } from '@tanstack/react-router'
import { ColumnDef } from '@tanstack/react-table'
import { type ReactNode, useCallback, useMemo } from 'react'

import { Badge } from '@/components/ui/Badge'
import { Button } from '@/components/ui/Button'
import { Checkbox } from '@/components/ui/Checkbox'
import { DataTable } from '@/components/ui/DataTable'
import DataTableColumnHeader from '@/components/ui/DataTable/DataTableColumnHeader.tsx'
import {
    DropdownMenuItem,
    DropdownMenuSeparator,
} from '@/components/ui/DropdownMenu'
import { SimpleEmptyState } from '@/components/ui/EmptyStates'
import Actions, { actionsColumn } from '@/components/ui/Table/Actions.tsx'
import LongText from '@/components/ui/Table/LongText.tsx'
import TagList from '@/components/ui/TagList.tsx'
import {
    Tooltip,
    TooltipContent,
    TooltipProvider,
    TooltipTrigger,
} from '@/components/ui/Tooltip'
import { Heading } from '@/components/ui/Typography'
import UserAvatar from '@/components/ui/UserAvatar.tsx'

/**
 * The status segments. The admin dashboard's "Needs attention" links open the
 * list on one of these, so the values are the API's `filter[status]` tokens.
 */
const STATUS_OPTIONS = [
    { label: msg`Failed`, value: 'failed' },
    { label: msg`Flagged`, value: 'flagged' },
    { label: msg`Suspended`, value: 'suspended' },
] as const

/**
 * The stages a server is in for a while. The dashboard links to them, and the
 * one the list is filtered to gets a segment as well.
 */
const STAGE_OPTIONS = [
    { label: msg`Ready`, value: 'ready' },
    { label: msg`Waiting for the owner`, value: 'waiting' },
    { label: msg`Installing`, value: 'installing' },
    { label: msg`Restoring`, value: 'restoring' },
    { label: msg`Migrating`, value: 'migrating' },
    { label: msg`Deleting`, value: 'deleting' },
] as const

type StatusCounts = Partial<
    Record<
        | 'all'
        | (typeof STATUS_OPTIONS)[number]['value']
        | (typeof STAGE_OPTIONS)[number]['value'],
        number
    >
>

/**
 * The counts come from the admin overview, which counts each token the same
 * way the list's filter matches it. A role without `overview.read` gets the
 * segments without counts rather than a request that is refused.
 */
const useStatusCounts = (refetchInterval: number): StatusCounts => {
    const { data: user } = useUser()
    const canReadOverview =
        user?.adminPermissions?.includes('overview.read') ?? false
    const { data } = useQuery({
        ...overviewQueries.metrics(),
        enabled: canReadOverview,
        refetchInterval,
    })

    if (!data) return {}

    return {
        all: data.servers.total,
        failed: data.servers.failed,
        flagged: data.servers.flagged,
        suspended: data.servers.suspended,
        ready: data.servers.ready,
        waiting: data.servers.waiting,
        installing: data.servers.installing,
        restoring: data.servers.restoring,
        migrating: data.servers.migrating,
        deleting: data.servers.deleting,
    }
}

const statusFilter = (
    counts: StatusCounts,
    selected: unknown
): DataTableFilterField<Server> => ({
    id: 'status',
    label: t`Status`,
    variant: 'segmented',
    count: counts.all,
    options: [
        ...STATUS_OPTIONS,
        ...STAGE_OPTIONS.filter(
            ({ value }) => Array.isArray(selected) && selected.includes(value)
        ),
    ].map(option => ({
        label: i18n._(option.label),
        value: option.value,
        count: counts[option.value],
    })),
})

/**
 * The lifecycle stage when it is not `ready`, and suspension, which is tracked
 * apart from both lifecycle and power state. Conditions are pills: a failure
 * in red, work in progress in blue, a suspension or bandwidth that is running
 * out in amber. A server with no
 * condition reads Ready, quietly (Servers board).
 */
const ServerStatus = ({ server }: { server: Server }) => {
    const { i18n } = useLingui()
    const { usage, limit } = server.bandwidth

    return server.lifecycle === ServerLifecycle.Ready &&
        !server.suspendedAt &&
        !server.waitsToMoveTo &&
        bandwidthStep(usage, limit) === null ? (
        <span className='text-faint'>
            <Trans>Ready</Trans>
        </span>
    ) : (
        <span className='flex items-center gap-1.5'>
            {server.lifecycle !== ServerLifecycle.Ready && (
                <Badge
                    variant={
                        server.lifecycle.endsWith('_failed') ? 'danger' : 'info'
                    }
                >
                    {i18n._(lifecycleLabels[server.lifecycle])}
                </Badge>
            )}
            {server.waitsToMoveTo && (
                <Badge variant='secondary'>
                    <Trans>Waiting to move</Trans>
                </Badge>
            )}
            {server.suspendedAt && (
                <Badge variant='warning'>
                    <Trans>Suspended</Trans>
                </Badge>
            )}
            <BandwidthBadge usage={usage} limit={limit} />
        </span>
    )
}

const ServerName = ({ server }: { server: Server }) => (
    <span className='flex min-w-0 items-center gap-2.5'>
        <ServerImageMark image={server.image} />
        <span className='flex min-w-0 items-center gap-1.5'>
            <Link
                className='text-foreground truncate font-medium underline-offset-4 hover:underline'
                to='/admin/servers/$serverId'
                params={{ serverId: String(server.id) }}
            >
                <LongText>{server.name}</LongText>
            </Link>
            {server.match?.field !== 'hostname' && (
                <ServerMatch match={server.match} />
            )}
            {server.flagReason && (
                <TooltipProvider>
                    <Tooltip>
                        <TooltipTrigger className='text-danger-text flex shrink-0 cursor-help'>
                            <IconAlertTriangle className='size-3.5' />
                            <span className='sr-only'>
                                <Trans>Flagged</Trans>
                            </span>
                        </TooltipTrigger>
                        <TooltipContent className='max-w-72'>
                            {describeServerFlag(
                                server.flagReason,
                                server.flagProperties
                            )}
                        </TooltipContent>
                    </Tooltip>
                </TooltipProvider>
            )}
        </span>
    </span>
)

/** The owner's picture beside their name (Servers board, Owner). */
const ServerOwnerName = ({ server }: { server: Server }) =>
    server.owner ? (
        <span className='text-muted-foreground flex min-w-0 items-center gap-2 whitespace-nowrap'>
            <UserAvatar
                name={server.owner.name}
                src={server.owner.avatarUrl}
                className='size-5 text-[11px]'
            />
            <span className='truncate'>
                <LongText>{server.owner.name}</LongText>
            </span>
        </span>
    ) : null

const columns = (
    renderActions: (server: Server) => ReactNode
): ColumnDef<Server>[] => [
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
            <span className='text-muted-foreground'>
                <LongText>{row.original.hostname}</LongText>
            </span>
        ),
    },
    {
        id: 'owner',
        accessorFn: server => server.owner?.name,
        enableSorting: true,
        header: ({ column }) => (
            <DataTableColumnHeader column={column} title={t`Owner`} />
        ),
        meta: {
            skeletonWidth: '5rem',
        },
        cell: ({ row }) => <ServerOwnerName server={row.original} />,
    },
    {
        id: 'node',
        accessorFn: server => server.node?.displayName,
        enableSorting: true,
        header: ({ column }) => (
            <DataTableColumnHeader column={column} title={t`Node`} />
        ),
        meta: {
            skeletonWidth: '4rem',
        },
        cell: ({ row }) => (
            <span className='text-muted-foreground whitespace-nowrap'>
                <LongText>{row.original.node?.displayName}</LongText>
            </span>
        ),
    },
    {
        id: 'tags',
        header: () => <Trans>Tags</Trans>,
        meta: {
            skeletonWidth: '4rem',
        },
        cell: ({ row }) => (
            <TagList tags={row.original.tags} to='/admin/servers' />
        ),
    },
    {
        header: () => <Trans>Power</Trans>,
        accessorKey: 'powerState',
        // The board's 104px column plus the cell's 16px of padding.
        size: 120,
        cell: ({ row }) => (
            <PowerStateBadge
                state={row.original.powerState}
                className='text-muted-foreground'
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
    actionsColumn<Server>(({ row }) => renderActions(row.original)),
]

/** The Node column's filter is by id, and its sort by name. */
const withNodeId = (params: QueryBuilderParams): ServerQueryParams => {
    const { node, ...filters } = params.filters ?? {}

    return node ? { ...params, filters: { ...filters, node_id: node } } : params
}

const ServersIndex = () => {
    const { queryParams: tableParams, tableProps } = useDataTable({
        urlFilters: ['status', 'tags', 'node'],
    })
    const queryParams = withNodeId(tableParams)
    const { data, isPlaceholderData, isError, refetch } =
        useServers(queryParams)
    const counts = useStatusCounts(listRefetchInterval(data))
    const isUnfiltered =
        !tableProps.query && tableProps.columnFilters.length === 0
    // The counts are up to 15 seconds old. The whole list knows its own.
    if (data && isUnfiltered && !isPlaceholderData)
        counts.all = data.pagination.total
    const { data: tags } = useServerTags()
    // A role that can't see the nodes gets the list without their filter.
    const canReadNodes = useAdminPermission('nodes.read')
    const { data: nodes } = useQuery({
        ...nodeQueries.list({ perPage: 100 }),
        enabled: canReadNodes,
    })
    const { requestDelete, dialog } = useServerDeletion()
    // Checkboxes only for a role that can do something with a selection.
    const canPower = useAdminPermission('servers.power')
    const canManage = useAdminPermission('servers.manage')

    const renderActions = useCallback(
        (server: Server) => (
            <>
                <ServerPowerActions server={server} />
                <DropdownMenuSeparator />
                <DropdownMenuItem
                    variant={'destructive'}
                    // The API refuses a server being migrated or already being
                    // deleted. One whose deletion failed can be deleted again.
                    disabled={
                        server.lifecycle === ServerLifecycle.Deleting ||
                        server.lifecycle === ServerLifecycle.Migrating
                    }
                    onClick={() => requestDelete(server)}
                >
                    <Trans>Delete</Trans>
                </DropdownMenuItem>
            </>
        ),
        [requestDelete]
    )
    // Kept across renders: TanStack renders a cell function as a component,
    // so a new one would remount an open row menu and close it.
    const tableColumns = useMemo(() => columns(renderActions), [renderActions])

    // No servers at all: the empty state is the page, with no title over it
    // (Empty board).
    if (data && data.pagination.total === 0 && isUnfiltered) {
        return (
            <SimpleEmptyState
                page
                illustration={'server'}
                title={t`No servers`}
                description={t`Create a server on one of your nodes, or import a VM already on one.`}
                action={
                    <>
                        <ImportServerButton />
                        <NewServerButton />
                    </>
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
                filterFields={[
                    statusFilter(
                        counts,
                        tableProps.columnFilters.find(
                            ({ id }) => id === 'status'
                        )?.value
                    ),
                    {
                        id: 'tags',
                        label: t`Tags`,
                        options: (tags ?? []).map(({ tag, serverCount }) => ({
                            label: tag,
                            value: tag,
                            count: serverCount,
                        })),
                    },
                    ...(nodes && nodes.items.length > 1
                        ? [
                              {
                                  id: 'node',
                                  label: t`Node`,
                                  options: nodes.items.map(node => ({
                                      label: node.displayName,
                                      value: String(node.id),
                                      count: node.serversCount,
                                  })),
                              },
                          ]
                        : []),
                ]}
                enableRowSelection={canPower || canManage}
                data={data}
                columns={tableColumns}
                isPlaceholderData={isPlaceholderData}
                isError={isError}
                onRetry={refetch}
                loadAllRows={() => getAllServers(queryParams)}
                bulkActions={(servers, clear) => (
                    <div className='flex items-center gap-1.5'>
                        {canPower && (
                            <ServerBulkPowerActions
                                servers={servers}
                                onDone={clear}
                            />
                        )}
                        {canManage && canReadNodes && (
                            <MigrateServersDialog
                                servers={servers}
                                onDone={clear}
                                trigger={
                                    <Button variant='outline'>
                                        <Trans>Migrate</Trans>
                                    </Button>
                                }
                            />
                        )}
                        {canManage && (
                            <ServerBulkTags servers={servers} onDone={clear} />
                        )}
                    </div>
                )}
                rightActions={
                    <>
                        <ImportServerButton />
                        <NewServerButton />
                    </>
                }
                mobileRow={row => {
                    const server = row.original
                    const name = isolate(server.name)

                    return (
                        <div
                            role='listitem'
                            className='flex items-center gap-3 py-3 pr-2 pl-4'
                        >
                            {/* The desktop table selects via its own checkbox
                                column, which mobile does not render, so the
                                bulk actions stay reachable through this one. */}
                            {(canPower || canManage) && (
                                <Checkbox
                                    checked={row.getIsSelected()}
                                    onCheckedChange={value =>
                                        row.toggleSelected(!!value)
                                    }
                                    aria-label={t`Select ${name}`}
                                />
                            )}
                            <div className='flex min-w-0 flex-1 flex-col gap-1'>
                                <ServerName server={server} />
                                <span className='text-hint text-muted-foreground truncate'>
                                    <LongText>{server.hostname}</LongText>
                                </span>
                                <span className='text-hint text-muted-foreground flex flex-wrap items-center gap-x-3 gap-y-1'>
                                    <PowerStateBadge
                                        state={server.powerState}
                                    />
                                    <ServerStatus server={server} />
                                    <TagList
                                        tags={server.tags}
                                        to='/admin/servers'
                                    />
                                </span>
                            </div>
                            <Actions>{renderActions(server)}</Actions>
                        </div>
                    )
                }}
                {...tableProps}
            />
            {dialog}
        </>
    )
}

export const Route = createLazyFileRoute('/_app/admin/_dashboard/servers/')({
    component: ServersIndex,
})
