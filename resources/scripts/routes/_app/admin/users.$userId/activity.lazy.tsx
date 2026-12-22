import { adminAuditQueries } from '@/features/audit/api.ts'
import AuditFeed from '@/features/audit/components/AuditFeed.tsx'
import usePagination from '@/hooks/use-pagination.ts'
import { msg } from '@lingui/core/macro'
import { Trans, useLingui } from '@lingui/react/macro'
import { useQuery } from '@tanstack/react-query'
import { createLazyFileRoute } from '@tanstack/react-router'
import { parseAsString, useQueryState } from 'nuqs'

import { PageToolbar } from '@/components/ui/PageToolbar'
import {
    SegmentedControl,
    SegmentedControlItem,
} from '@/components/ui/ToggleGroup'
import { Heading } from '@/components/ui/Typography'

/**
 * Two different questions, and the same account answers them differently:
 * what this person did, and what was done to their account (by an admin, or
 * by the panel). Filtering on `actor_id` gets the first; `subject_id` plus the
 * morph type gets the second.
 */
const VIEWS = [
    { value: 'by', label: msg`By this user` },
    { value: 'to', label: msg`To this account` },
] as const

/** The morph value Eloquent stores for a User subject: no morph map is registered. */
const USER_SUBJECT_TYPE = 'App\\Models\\User'

const UserActivity = () => {
    const { t, i18n } = useLingui()
    const { userId } = Route.useParams()
    const numericUserId = Number(userId)
    const { page, setPage } = usePagination()
    const [view, setView] = useQueryState(
        'view',
        parseAsString.withDefault('by')
    )

    const { data, isLoading, isError, refetch } = useQuery(
        adminAuditQueries.list({
            page,
            filters:
                view === 'to'
                    ? {
                          subject_id: numericUserId,
                          subject_type: USER_SUBJECT_TYPE,
                      }
                    : { actor_id: numericUserId },
        })
    )

    // One column of events, narrower than the content area (Audit board).
    return (
        <div className={'mx-auto flex w-full max-w-[880px] flex-col gap-5'}>
            <Heading>
                <Trans>Activity</Trans>
            </Heading>
            <PageToolbar>
                <SegmentedControl
                    value={view}
                    onValueChange={value => {
                        setView(value)
                        // A narrower view can otherwise land the reader on a
                        // page that no longer exists, showing an empty list
                        // over a non-empty result.
                        setPage(1)
                    }}
                    aria-label={t`Activity`}
                >
                    {VIEWS.map(option => (
                        <SegmentedControlItem
                            key={option.value}
                            value={option.value}
                        >
                            {i18n._(option.label)}
                        </SegmentedControlItem>
                    ))}
                </SegmentedControl>
            </PageToolbar>

            <AuditFeed
                data={data}
                isLoading={isLoading}
                isError={isError}
                onRetry={refetch}
                page={page}
                onPageChange={setPage}
                showSubject={view === 'by'}
                emptyTitle={t`No activity`}
            />
        </div>
    )
}

export const Route = createLazyFileRoute('/_app/admin/users/$userId/activity')({
    component: UserActivity,
})
