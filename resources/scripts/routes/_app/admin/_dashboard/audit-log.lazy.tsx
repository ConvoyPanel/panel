import { adminAuditQueries } from '@/features/audit/api.ts'
import AuditFeed from '@/features/audit/components/AuditFeed.tsx'
import usePagination from '@/hooks/use-pagination.ts'
import { msg } from '@lingui/core/macro'
import { Trans, useLingui } from '@lingui/react/macro'
import { useQuery } from '@tanstack/react-query'
import { createLazyFileRoute } from '@tanstack/react-router'
import { parseAsString, useQueryState } from 'nuqs'

import { SimpleEmptyState } from '@/components/ui/EmptyStates'
import { PageToolbar } from '@/components/ui/PageToolbar'
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/Select'
import { Heading } from '@/components/ui/Typography'

/**
 * Prefix filters over the dotted event key. The backend matches `event LIKE '<area>%'`, so one
 * entry here covers every event in that area without listing them.
 */
const AREAS = [
    { value: 'all', label: msg`All activity` },
    { value: 'auth', label: msg`Authentication` },
    { value: 'account', label: msg`Accounts` },
    { value: 'server', label: msg`Server actions` },
    { value: 'admin.server', label: msg`Admin: servers` },
    { value: 'admin.node', label: msg`Admin: nodes` },
    { value: 'admin.user', label: msg`Admin: users` },
    { value: 'admin.token', label: msg`Admin: tokens` },
    { value: 'admin.webhook', label: msg`Admin: webhooks` },
    { value: 'admin.address', label: msg`Admin: addressing` },
    { value: 'admin.image', label: msg`Admin: definitions` },
    { value: 'admin.settings', label: msg`Admin: settings` },
] as const

const AdminAuditLog = () => {
    const { t, i18n } = useLingui()
    const { page, setPage } = usePagination()
    const [area, setArea] = useQueryState(
        'area',
        parseAsString.withDefault('all')
    )

    const { data, isLoading, isError, refetch } = useQuery(
        adminAuditQueries.list({
            page,
            // `filters`, not `filter` — withQueryBuilderParams reads the plural key, and a spread
            // of an object literal skips TypeScript's excess-property check, so the wrong one just
            // vanishes and the list comes back unfiltered.
            ...(area === 'all' ? {} : { filters: { area } }),
        })
    )

    // Nothing recorded at all: the empty state is the page (Empty board).
    if (data && data.pagination.total === 0 && area === 'all') {
        return (
            <SimpleEmptyState
                page
                illustration={'log'}
                title={t`No activity`}
            />
        )
    }

    // One column of events, narrower than the content area (Audit board).
    return (
        <div className={'mx-auto flex w-full max-w-[880px] flex-col gap-5'}>
            <Heading>
                <Trans>Audit log</Trans>
            </Heading>
            <PageToolbar>
                <Select
                    value={area}
                    onValueChange={value => {
                        setArea(value)
                        // Otherwise a narrower filter can land the reader on a page that no
                        // longer exists, showing an empty list over a non-empty result.
                        setPage(1)
                    }}
                >
                    <SelectTrigger
                        className={'w-[220px]'}
                        aria-label={t`Filter activity`}
                    >
                        {/* Base UI renders the raw value unless given a formatter, which would
                            show "admin.node" where the reader expects "Admin: nodes". */}
                        <SelectValue>
                            {(value: string) =>
                                i18n._(
                                    (
                                        AREAS.find(
                                            option => option.value === value
                                        ) ?? AREAS[0]
                                    ).label
                                )
                            }
                        </SelectValue>
                    </SelectTrigger>
                    <SelectContent>
                        {AREAS.map(option => (
                            <SelectItem key={option.value} value={option.value}>
                                {i18n._(option.label)}
                            </SelectItem>
                        ))}
                    </SelectContent>
                </Select>
            </PageToolbar>
            <AuditFeed
                data={data}
                isLoading={isLoading}
                isError={isError}
                onRetry={refetch}
                page={page}
                onPageChange={setPage}
                showSubject
                emptyTitle={t`No matching activity`}
            />
        </div>
    )
}

export const Route = createLazyFileRoute('/_app/admin/_dashboard/audit-log')({
    component: AdminAuditLog,
})
