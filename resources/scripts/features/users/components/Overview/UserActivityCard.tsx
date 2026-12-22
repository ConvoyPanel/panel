import { adminAuditQueries } from '@/features/audit/api.ts'
import AuditEntryRow from '@/features/audit/components/AuditEntryRow.tsx'
import { Trans, useLingui } from '@lingui/react/macro'
import { IconHistory } from '@tabler/icons-react'
import { useQuery } from '@tanstack/react-query'
import { Link } from '@tanstack/react-router'

import { Button } from '@/components/ui/Button'
import {
    Card,
    CardAction,
    CardContent,
    CardHeader,
    CardRow,
    CardTitle,
} from '@/components/ui/Card'
import {
    CollectionErrorState,
    SimpleEmptyState,
} from '@/components/ui/EmptyStates'
import Skeleton from '@/components/ui/Skeleton.tsx'

interface Props {
    userId: number
}

const PREVIEW_COUNT = 5

/**
 * The account's own recent actions: what they did, not what was done to
 * them. The Activity tab carries both. One event per row, as on the Audit
 * board.
 */
const UserActivityCard = ({ userId }: Props) => {
    const { t } = useLingui()
    const { data, isLoading, isError, refetch } = useQuery(
        adminAuditQueries.list({
            page: 1,
            perPage: PREVIEW_COUNT,
            filters: { actor_id: userId },
        })
    )

    const hasEntries = !!data && data.items.length > 0

    return (
        <Card>
            <CardHeader>
                <CardTitle>
                    <Trans>Recent activity</Trans>
                </CardTitle>
                {hasEntries && (
                    <CardAction>
                        <Button asChild variant={'outline'}>
                            <Link
                                to={'/admin/users/$userId/activity'}
                                params={{ userId: String(userId) }}
                            >
                                <Trans>View all</Trans>
                            </Link>
                        </Button>
                    </CardAction>
                )}
            </CardHeader>
            {isError && !data ? (
                <CardContent>
                    <CollectionErrorState onRetry={refetch} />
                </CardContent>
            ) : isLoading || !data ? (
                <CardContent variant={'rows'}>
                    {Array.from({ length: 3 }).map((_, index) => (
                        <CardRow key={index} className={'min-h-14'}>
                            <Skeleton className={'h-8 w-full'} />
                        </CardRow>
                    ))}
                </CardContent>
            ) : !hasEntries ? (
                <CardContent>
                    <SimpleEmptyState
                        illustration={'none'}
                        icon={IconHistory}
                        title={t`No activity`}
                    />
                </CardContent>
            ) : (
                <CardContent variant={'rows'} role={'list'}>
                    {data.items.map(entry => (
                        <AuditEntryRow
                            key={entry.id}
                            entry={entry}
                            showSubject
                        />
                    ))}
                </CardContent>
            )}
        </Card>
    )
}

export default UserActivityCard
