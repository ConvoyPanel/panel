import { useUser } from '@/features/auth/api.ts'
import useAdminPermission from '@/features/auth/use-admin-permission.ts'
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
import ServerAddresses from '@/features/servers/components/admin/ServerAddresses.tsx'
import ServerBulkPowerActions from '@/features/servers/components/admin/ServerBulkPowerActions.tsx'
import ServerBulkSuspension from '@/features/servers/components/admin/ServerBulkSuspension.tsx'
import ServerBulkTags from '@/features/servers/components/admin/ServerBulkTags.tsx'
import ServerRowActions from '@/features/servers/components/admin/ServerRowActions.tsx'
import MigrateServerModal from '@/features/servers/components/admin/detail/MigrateServerModal.tsx'
import { ownerFilterQuery } from '@/features/servers/components/admin/owner-filter.ts'
import useServerDeletion from '@/features/servers/components/admin/use-server-deletion.tsx'
import useServerSuspension from '@/features/servers/components/admin/use-server-suspension.ts'
import { formatBytes } from '@/features/servers/components/client/Overview/usage.ts'
import { describeServerFlag } from '@/features/servers/flag-copy.ts'
import ImportServerButton from '@/features/servers/import/components/ImportServerButton.tsx'
import { lifecycleLabels } from '@/features/servers/lifecycle.ts'
import useDataTable from '@/hooks/use-data-table.ts'
import { DataTableFilterField } from '@/types/data-table.ts'
import { Server, ServerLifecycle } from '@/types/server.ts'
import { cn } from '@/utils'
import { isolate } from '@/utils/bidi.ts'
import type { QueryBuilderParams } from '@/utils/http.ts'
import { i18n } from '@lingui/core'
import { msg, t } from '@lingui/core/macro'
import { Trans, useLingui } from '@lingui/react/macro'
import { IconAlertTriangle } from '@tabler/icons-react'
import { useQuery } from '@tanstack/react-query'
import { Link, createLazyFileRoute } from '@tanstack/react-router'
import { ColumnDef } from '@tanstack/react-table'
import { type ReactNode, useCallback, useMemo, useRef, useState } from 'react'

import { Badge } from '@/components/ui/Badge'
import { Checkbox } from '@/components/ui/Checkbox'
import { DataTable } from '@/components/ui/DataTable'
import DataTableColumnHeader from '@/components/ui/DataTable/DataTableColumnHeader.tsx'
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
 * What the server is doing, in one place: running or stopped, or the stage and
 * the suspension that say more than its power does. Conditions are pills: a
 * failure in red, work in progress in blue, a suspension in amber.
 */
const ServerStatus = ({ server }: { server: Server }) => {
    const { i18n } = useLingui()

    return server.lifecycle === ServerLifecycle.Ready && !server.suspendedAt ? (
        <PowerStateBadge
            state={server.powerState}
            className='text-muted-foreground'
        />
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
            {server.suspendedAt && (
                <Badge variant='warning'>
                    <Trans>Suspended</Trans>
                </Badge>
            )}
        </span>
    )
}

const FlagMark = ({ server }: { server: Server }) =>
    server.flagReason && (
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
    )

/**
 * The name, with the hostname in small type under it when that's another one.
 * Both lines fit the height of a row with one.
 */
const ServerName = ({ server }: { server: Server }) => {
    const { name, hostname, match } = server
    const hasHostname = hostname !== name
    // Not again what the row says already.
    const shown =
        match?.field === 'hostname' || match?.value === server.address
            ? null
            : match

    return (
        <span className='flex min-w-0 items-center gap-2.5'>
            <ServerImageMark image={server.image} />
            <span className='flex min-w-0 flex-col'>
                <span className='flex min-w-0 items-center gap-1.5'>
                    <Link
                        className={cn(
                            'text-foreground truncate font-medium underline-offset-4 hover:underline',
                            hasHostname && 'leading-[18px]'
                        )}
                        to='/admin/servers/$serverId'
                        params={{ serverId: String(server.id) }}
                    >
                        <LongText>{name}</LongText>
                    </Link>
                    <ServerMatch match={shown} />
                    <FlagMark server={server} />
                </span>
                {hasHostname && (
                    <bdi
                        title={hostname}
                        className='text-muted-foreground truncate text-xs leading-[13px] @md:max-w-28 @5xl:max-w-44 @7xl:max-w-72'
                    >
                        {hostname}
                    </bdi>
                )}
            </span>
        </span>
    )
}

const linkClass =
    'text-muted-foreground hover:text-foreground underline-offset-4 hover:underline'

/** The owner's picture beside their name (Servers board, Owner). */
const ServerOwnerName = ({ server }: { server: Server }) => {
    const canReadUsers = useAdminPermission('users.read')
    if (!server.owner) return null

    const owner = (
        <>
            <UserAvatar
                name={server.owner.name}
                src={server.owner.avatarUrl}
                className='size-5 text-[11px]'
            />
            <LongText className='min-w-0 @md:max-w-[20ch]'>
                {server.owner.name}
            </LongText>
        </>
    )
    const className = 'flex min-w-0 items-center gap-2 whitespace-nowrap'

    return canReadUsers ? (
        <Link
            to='/admin/users/$userId'
            params={{ userId: String(server.owner.id) }}
            className={cn(linkClass, className)}
        >
            {owner}
        </Link>
    ) : (
        <span className={cn('text-muted-foreground', className)}>{owner}</span>
    )
}

const ServerNodeName = ({ server }: { server: Server }) => {
    const canReadNodes = useAdminPermission('nodes.read')
    const name = (
        <LongText className='@md:max-w-[20ch]'>
            {server.node?.displayName}
        </LongText>
    )

    return canReadNodes ? (
        <Link
            to='/admin/nodes/$nodeId'
            params={{ nodeId: String(server.nodeId) }}
            className={cn(linkClass, 'inline-block whitespace-nowrap')}
        >
            {name}
        </Link>
    ) : (
        <span className='text-muted-foreground whitespace-nowrap'>{name}</span>
    )
}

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
        accessorKey: 'address',
        header: () => <Trans>Address</Trans>,
        meta: {
            skeletonWidth: '6rem',
        },
        cell: ({ row }) => (
            <ServerAddresses addresses={row.original.addresses} />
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
        cell: ({ row }) => <ServerNodeName server={row.original} />,
    },
    {
        id: 'size',
        header: () => <Trans>Size</Trans>,
        meta: {
            skeletonWidth: '8rem',
        },
        cell: ({ row: { original: server } }) => (
            <span className='text-muted-foreground whitespace-nowrap tabular-nums'>
                {`${server.cpu} vCPU · ${formatBytes(server.memory)} · ${formatBytes(server.disk)}`}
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
        id: 'status',
        header: () => <Trans>Status</Trans>,
        size: 116,
        cell: ({ row }) => <ServerStatus server={row.original} />,
        meta: {
            skeletonWidth: '4rem',
        },
    },
    actionsColumn<Server>(({ row }) => renderActions(row.original)),
]

/** The Node and Owner columns filter by id, and sort by name. */
const withIds = (params: QueryBuilderParams): ServerQueryParams => {
    const { node, owner, ...filters } = params.filters ?? {}

    return {
        ...params,
        filters: {
            ...filters,
            ...(node && { node_id: node }),
            ...(owner && { user_id: owner }),
        },
    }
}

const ServersIndex = () => {
    const { queryParams: tableParams, tableProps } = useDataTable({
        urlFilters: ['status', 'tags', 'node', 'owner'],
    })
    const queryParams = withIds(tableParams)
    const { data, isPlaceholderData, isError, refetch } =
        useServers(queryParams)
    const totals = useStatusCounts(listRefetchInterval(data))
    const isUnfiltered =
        !tableProps.query && tableProps.columnFilters.length === 0
    const pickedStatus = tableProps.columnFilters.find(
        ({ id }) => id === 'status'
    )?.value
    const isNarrowed =
        !!tableProps.query ||
        tableProps.columnFilters.some(({ id }) => id !== 'status')
    const segment = Array.isArray(pickedStatus)
        ? pickedStatus.length === 1
            ? pickedStatus[0]
            : null
        : 'all'
    // The counts are of every server. With a search or another filter only the
    // open segment's is known: what the list found. Without, they're up to 15
    // seconds old, and the whole list knows its own.
    const counts: StatusCounts = {
        ...(!isNarrowed && totals),
        ...(data &&
            !isPlaceholderData &&
            segment &&
            (isNarrowed || isUnfiltered) && {
                [segment]: data.pagination.total,
            }),
    }
    const { data: tags } = useServerTags()
    const canReadUsers = useAdminPermission('users.read')
    // A role that can't see the nodes gets the list without their filter.
    const canReadNodes = useAdminPermission('nodes.read')
    const { data: nodes } = useQuery({
        ...nodeQueries.list({ perPage: 100 }),
        enabled: canReadNodes,
    })
    const { requestDelete, dialog } = useServerDeletion()
    const { toggle: toggleSuspension } = useServerSuspension()
    // The last one stays while its dialog closes.
    const [migrating, setMigrating] = useState<Server | null>(null)
    const [isMigrateOpen, setMigrateOpen] = useState(false)
    // Checkboxes only for a role that can do something with a selection.
    const canPower = useAdminPermission('servers.power')
    const canManage = useAdminPermission('servers.manage')

    // Read when an item is clicked, so the menus don't depend on it.
    const suspend = useRef(toggleSuspension)
    suspend.current = toggleSuspension

    const renderActions = useCallback(
        (server: Server) => (
            <ServerRowActions
                server={server}
                onMigrate={server => {
                    setMigrating(server)
                    setMigrateOpen(true)
                }}
                onSuspend={server => void suspend.current(server)}
                onDelete={requestDelete}
            />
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
                    statusFilter(counts, pickedStatus),
                    {
                        id: 'tags',
                        label: t`Tags`,
                        options: (tags ?? []).map(({ tag, serverCount }) => ({
                            label: tag,
                            value: tag,
                            count: serverCount,
                        })),
                    },
                    ...(canReadUsers
                        ? [
                              {
                                  id: 'owner',
                                  label: t`Owner`,
                                  search: ownerFilterQuery,
                              },
                          ]
                        : []),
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
                        {canManage && (
                            <>
                                <ServerBulkSuspension
                                    servers={servers}
                                    onDone={clear}
                                />
                                <ServerBulkTags
                                    servers={servers}
                                    onDone={clear}
                                />
                            </>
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
                                <ServerAddresses
                                    fit
                                    addresses={server.addresses}
                                    className='text-hint'
                                />
                                <span className='text-hint text-muted-foreground truncate'>
                                    {[
                                        server.owner?.name,
                                        server.node?.displayName,
                                    ]
                                        .filter(name => name !== undefined)
                                        .map(isolate)
                                        .join(' · ')}
                                </span>
                                <span className='text-hint text-muted-foreground flex flex-wrap items-center gap-x-3 gap-y-1'>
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
            {migrating && (
                <MigrateServerModal
                    server={migrating}
                    open={isMigrateOpen}
                    onOpenChange={setMigrateOpen}
                />
            )}
        </>
    )
}

export const Route = createLazyFileRoute('/_app/admin/_dashboard/servers/')({
    component: ServersIndex,
})
