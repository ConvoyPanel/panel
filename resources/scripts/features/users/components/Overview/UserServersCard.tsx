import { useServers } from '@/features/servers/admin/api.ts'
import PowerStateBadge from '@/features/servers/components/PowerStateBadge.tsx'
import type { UserResources } from '@/types/admin/user.ts'
import { Server } from '@/types/server.ts'
import { plural } from '@lingui/core/macro'
import { Trans, useLingui } from '@lingui/react/macro'
import { IconServer } from '@tabler/icons-react'
import { Link } from '@tanstack/react-router'
import byteSize from 'byte-size'

import { Badge } from '@/components/ui/Badge.tsx'
import { Button } from '@/components/ui/Button'
import {
    Card,
    CardContent,
    CardFooter,
    CardHeader,
    CardTitle,
} from '@/components/ui/Card'
import { CardTable, type CardTableColumn } from '@/components/ui/CardTable'
import {
    CollectionErrorState,
    SimpleEmptyState,
} from '@/components/ui/EmptyStates'
import Skeleton from '@/components/ui/Skeleton.tsx'

interface Props {
    userId: number
    resources: UserResources | undefined
}

const PREVIEW_COUNT = 5

const format = (bytes: number) => {
    const size = byteSize(bytes, { units: 'iec', precision: 0 })

    return `${size.value} ${size.unit}`
}

const columns: CardTableColumn<Server>[] = [
    {
        key: 'name',
        header: <Trans>Name</Trans>,
        fill: true,
        cell: server => (
            <span className={'flex min-w-0 items-center gap-1.5'}>
                <Link
                    className={
                        'text-foreground truncate font-medium underline-offset-4 hover:underline'
                    }
                    to={'/admin/servers/$serverId'}
                    params={{ serverId: String(server.id) }}
                >
                    <bdi>{server.name}</bdi>
                </Link>
                {/* Separate from power state, not a value of it: a
                    suspended server can be running. */}
                {server.suspendedAt && (
                    <Badge variant={'warning'}>
                        <Trans>Suspended</Trans>
                    </Badge>
                )}
            </span>
        ),
    },
    {
        key: 'power',
        header: <Trans>Power</Trans>,
        className: 'text-muted-foreground',
        cell: server => <PowerStateBadge state={server.powerState} />,
    },
    {
        key: 'size',
        header: <Trans>Size</Trans>,
        // Too wide for a phone beside the name and power; the Servers tab
        // has it.
        headerClassName: 'max-sm:hidden',
        className:
            'text-muted-foreground whitespace-nowrap tabular-nums max-sm:hidden',
        cell: server =>
            `${server.cpu} vCPU · ${format(server.memory)} · ${format(server.disk)}`,
    },
]

/**
 * The first few servers the account owns, with the same power dot the admin
 * list uses. The full table, searchable and with the row actions, is on the
 * Servers tab; the footer links there and counts what is not ready.
 */
const UserServersCard = ({ userId, resources }: Props) => {
    const { t } = useLingui()
    const { data, isLoading, isError, refetch } = useServers({
        page: 1,
        perPage: PREVIEW_COUNT,
        filters: { user_id: userId },
    })

    const total = data?.pagination.total ?? 0

    if (isError && !data) {
        return (
            <Card>
                <CardHeader>
                    <CardTitle>
                        <Trans>Servers</Trans>
                    </CardTitle>
                </CardHeader>
                <CardContent>
                    <CollectionErrorState onRetry={refetch} />
                </CardContent>
            </Card>
        )
    }

    if (isLoading || !data) {
        return (
            <Card>
                <CardHeader>
                    <CardTitle>
                        <Trans>Servers</Trans>
                    </CardTitle>
                </CardHeader>
                <CardContent>
                    <Skeleton className={'h-32 w-full'} />
                </CardContent>
            </Card>
        )
    }

    /*
     * Suspension and an unfinished build are separate facts about a server and
     * a server can be both, so they are listed rather than summed.
     */
    const { suspendedCount = 0, unbuiltCount = 0 } = resources ?? {}
    const notes = resources
        ? [
              suspendedCount > 0 &&
                  plural(suspendedCount, {
                      one: '# suspended',
                      other: '# suspended',
                  }),
              unbuiltCount > 0 &&
                  plural(unbuiltCount, {
                      one: '# not built',
                      other: '# not built',
                  }),
          ].filter(Boolean)
        : []

    return (
        <Card>
            <CardTable
                title={t`Servers`}
                caption={t`Servers this account owns`}
                rows={data.items}
                rowKey={server => server.id}
                columns={columns}
                empty={
                    <SimpleEmptyState
                        illustration={'none'}
                        icon={IconServer}
                        title={t`No servers`}
                    />
                }
            />
            {total > 0 && (
                <CardFooter>
                    <span>
                        {[
                            plural(total, {
                                one: '# server',
                                other: '# servers',
                            }),
                            ...notes,
                        ].join(' · ')}
                    </span>
                    <Button asChild variant={'outline'}>
                        <Link
                            to={'/admin/users/$userId/servers'}
                            params={{ userId: String(userId) }}
                        >
                            <Trans>View all</Trans>
                        </Link>
                    </Button>
                </CardFooter>
            )}
        </Card>
    )
}

export default UserServersCard
