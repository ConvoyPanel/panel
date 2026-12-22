import {
    useApplyRestoredSettings,
    useServer,
} from '@/features/servers/admin/api.ts'
import DeploymentFailureNotice from '@/features/servers/components/admin/detail/DeploymentFailureNotice.tsx'
import MigrationProgressCard from '@/features/servers/components/admin/detail/MigrationProgressCard.tsx'
import ServerDetailToolbar from '@/features/servers/components/admin/detail/ServerDetailToolbar.tsx'
import AddressesCard from '@/features/servers/components/client/Overview/AddressesCard.tsx'
import ServerHeading from '@/features/servers/components/client/Overview/ServerHeading.tsx'
import SpecificationsCard, {
    type Specification,
} from '@/features/servers/components/client/Overview/SpecificationsCard.tsx'
import UsageCard from '@/features/servers/components/client/Overview/UsageCard.tsx'
import { formatBytes } from '@/features/servers/components/client/Overview/usage.ts'
import { serverQueries as clientServerQueries } from '@/features/servers/detail/api.ts'
import { describeServerFlag } from '@/features/servers/flag-copy.ts'
import { isUsable } from '@/features/servers/lifecycle.ts'
import { serverStateQueries } from '@/features/servers/state/api.ts'
import { useUser } from '@/features/users/api.ts'
import { type Server, ServerLifecycle } from '@/types/server.ts'
import { cn } from '@/utils'
import { getApiErrorMessage } from '@/utils/http.ts'
import { useQuery } from '@tanstack/react-query'
import { Link } from '@tanstack/react-router'
import { format } from 'date-fns'

import { pollUntilNotFound } from '@/lib/query-client.ts'

import { Alert, AlertDescription, AlertTitle } from '@/components/ui/Alert'
import { Badge } from '@/components/ui/Badge'
import { Button } from '@/components/ui/Button'
import {
    Card,
    CardContent,
    CardDetail,
    CardHeader,
    CardTitle,
} from '@/components/ui/Card'
import CopyValue from '@/components/ui/CopyValue.tsx'
import { toast } from '@/components/ui/Toast'
import UserAvatar from '@/components/ui/UserAvatar.tsx'

interface Props {
    serverId: number
}

type Tone = 'neutral' | 'info' | 'danger'

/* Every stage but Ready is a condition worth a pill: work in progress is info,
   a failure is danger. */
const lifecycles: Partial<Record<ServerLifecycle, [string, Tone]>> = {
    [ServerLifecycle.DeferredOsSelection]: ['Awaiting OS selection', 'neutral'],
    [ServerLifecycle.Installing]: ['Installing', 'info'],
    [ServerLifecycle.InstallFailed]: ['Install failed', 'danger'],
    [ServerLifecycle.RestoringBackup]: ['Restoring backup', 'info'],
    [ServerLifecycle.Migrating]: ['Migrating', 'info'],
    [ServerLifecycle.MigrationFailed]: ['Migration failed', 'danger'],
    [ServerLifecycle.Deleting]: ['Deleting', 'info'],
    [ServerLifecycle.DeletionFailed]: ['Deletion failed', 'danger'],
}

const linkClass =
    'text-foreground underline-offset-4 hover:underline focus-visible:shadow-focus rounded-sm outline-none'

const Owner = ({ userId }: { userId: number }) => {
    const { data: user } = useUser(userId)

    return (
        <Link
            to={'/admin/users/$userId'}
            params={{ userId: String(userId) }}
            className={cn(linkClass, 'inline-flex items-center gap-2')}
        >
            <UserAvatar
                name={user?.name}
                src={user?.avatarUrl}
                className={'size-5 text-[11px]'}
            />
            {user?.name ?? `User ${userId}`}
        </Link>
    )
}

const ApplySettingsButton = ({ uuid }: { uuid: string }) => {
    const { mutate, isPending } = useApplyRestoredSettings()

    return (
        <Button
            size={'sm'}
            variant={'outline'}
            className={'mt-2 self-start'}
            loading={isPending}
            onClick={() =>
                mutate(uuid, {
                    onError: e =>
                        toast.add({
                            title: getApiErrorMessage(
                                e,
                                "Couldn't apply the settings"
                            ),
                            type: 'error',
                        }),
                })
            }
        >
            Apply settings again
        </Button>
    )
}

/* The allocations. Node sits with Details (where it runs, who owns it) so the
   two trays side by side hold five rows each and keep their 44px rows. */
const specifications = (server: Server): Specification[] => [
    { label: 'CPU', value: `${server.cpu} vCPU` },
    { label: 'Memory', value: formatBytes(server.memory) },
    { label: 'Disk', value: formatBytes(server.disk) },
    {
        label: 'Bandwidth',
        value:
            server.bandwidth.limit === -1
                ? 'Unmetered'
                : formatBytes(server.bandwidth.limit),
    },
    {
        label: 'Backups',
        value:
            server.backup.countLimit === -1
                ? 'Unlimited'
                : String(server.backup.countLimit),
    },
]

/**
 * The admin server overview: the client overview's structure (Main board)
 * with what an administrator works from: where it runs, who owns it and how
 * Proxmox and integrations know it.
 *
 * Usage history and disk use come from the admin API. Addresses have no
 * admin endpoint, so they are still read through the client API, which
 * refuses an administrator without servers.manage; the Addresses tray then
 * stays out rather than showing an error.
 */
const ServerDetailOverview = ({ serverId }: Props) => {
    const { data: server } = useServer(serverId)
    const isReady =
        !!server && isUsable(server.lifecycle) && !server.suspendedAt

    const state = useQuery({
        ...serverStateQueries.detail(server?.uuid ?? ''),
        enabled: !!server?.uuid && isReady,
        refetchInterval: pollUntilNotFound(2_000),
    })
    // No admin endpoint lists a server's addresses (see above).
    const { data: addresses, isError: addressesFailed } = useQuery({
        ...clientServerQueries.addresses(server?.uuid ?? ''),
        enabled: !!server?.uuid && isReady,
    })

    const lifecycle = server ? lifecycles[server.lifecycle] : undefined
    const conditions = server &&
        (lifecycle || server.suspendedAt || server.flaggedAt) && (
            <>
                {lifecycle && (
                    <Badge variant={lifecycle[1]}>{lifecycle[0]}</Badge>
                )}
                {server.suspendedAt && (
                    <Badge variant={'warning'}>Suspended</Badge>
                )}
                {server.flaggedAt && <Badge variant={'danger'}>Flagged</Badge>}
            </>
        )

    return (
        <>
            <ServerHeading
                name={server?.name}
                hostname={server?.hostname}
                state={state.data}
                unknown={state.isError && !state.data}
                hideState={!!server && !isReady}
                conditions={conditions || undefined}
            />

            {server && (
                <ServerDetailToolbar
                    server={server}
                    state={state.data}
                    unknown={state.isError && !state.data}
                />
            )}

            {server && <DeploymentFailureNotice server={server} />}
            {server?.lifecycle === ServerLifecycle.Migrating && (
                <MigrationProgressCard server={server} />
            )}

            {server && isReady && (
                <UsageCard
                    source={'admin'}
                    uuid={server.uuid}
                    server={server}
                    live={state.data}
                    liveUpdatedAt={state.dataUpdatedAt}
                    liveUnknown={state.isError && !state.data}
                />
            )}

            <div
                className={
                    'grid grid-cols-[repeat(auto-fit,minmax(min(380px,100%),1fr))] gap-5'
                }
            >
                <SpecificationsCard
                    rows={server && specifications(server)}
                    notice={
                        server?.flagReason && (
                            <CardContent>
                                <Alert variant={'warning'}>
                                    <AlertTitle>Flagged</AlertTitle>
                                    <AlertDescription>
                                        {describeServerFlag(
                                            server.flagReason,
                                            server.flagProperties
                                        )}
                                        {server.flagReason ===
                                            'restore_incomplete' &&
                                            isReady && (
                                                <ApplySettingsButton
                                                    uuid={server.uuid}
                                                />
                                            )}
                                    </AlertDescription>
                                </Alert>
                            </CardContent>
                        )
                    }
                />
                <Card>
                    <CardHeader>
                        <CardTitle>Details</CardTitle>
                    </CardHeader>
                    <CardContent variant={'rows'} as={'dl'}>
                        {server && (
                            <>
                                <CardDetail label={'Node'}>
                                    <Link
                                        to={'/admin/nodes/$nodeId'}
                                        params={{
                                            nodeId: String(server.nodeId),
                                        }}
                                        className={linkClass}
                                    >
                                        {server.node?.displayName ??
                                            `Node ${server.nodeId}`}
                                    </Link>
                                </CardDetail>
                                <CardDetail label={'Owner'}>
                                    <Owner userId={server.userId} />
                                </CardDetail>
                                <CardDetail label={'VMID'}>
                                    <CopyValue
                                        label={'VMID'}
                                        value={String(server.vmid)}
                                    />
                                </CardDetail>
                                <CardDetail
                                    label={'UUID'}
                                    valueClassName={'truncate'}
                                >
                                    <CopyValue
                                        label={'UUID'}
                                        value={server.uuid}
                                    />
                                </CardDetail>
                                {server.externalId && (
                                    <CardDetail
                                        label={'External ID'}
                                        valueClassName={'truncate'}
                                    >
                                        <CopyValue
                                            label={'external ID'}
                                            value={server.externalId}
                                        />
                                    </CardDetail>
                                )}
                                <CardDetail label={'Created'}>
                                    {format(server.createdAt, 'MMM d, yyyy')}
                                </CardDetail>
                                {server.description && (
                                    <CardDetail
                                        label={'Description'}
                                        valueClassName={'truncate font-normal'}
                                    >
                                        {server.description}
                                    </CardDetail>
                                )}
                            </>
                        )}
                    </CardContent>
                </Card>
            </div>

            {isReady && !addressesFailed && (
                <AddressesCard addresses={addresses} />
            )}
        </>
    )
}

export default ServerDetailOverview
