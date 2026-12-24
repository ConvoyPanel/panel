import {
    type AuditListParams,
    adminAuditQueries,
} from '@/features/audit/api.ts'
import AuditFeed from '@/features/audit/components/AuditFeed.tsx'
import DateRangeFilter from '@/features/audit/components/DateRangeFilter.tsx'
import RecordFilter from '@/features/audit/components/RecordFilter.tsx'
import { SERVER_SUBJECT_TYPE } from '@/features/audit/subject-types.ts'
import useAdminPermission from '@/features/auth/use-admin-permission.ts'
import { getServers, useServer } from '@/features/servers/admin/api.ts'
import { matchLabel } from '@/features/servers/components/ServerMatch.tsx'
import { getUsers, useUser } from '@/features/users/api.ts'
import usePagination from '@/hooks/use-pagination.ts'
import { msg } from '@lingui/core/macro'
import { Trans, useLingui } from '@lingui/react/macro'
import { useQuery } from '@tanstack/react-query'
import { createLazyFileRoute } from '@tanstack/react-router'
import { endOfDay, isValid, parseISO, startOfDay } from 'date-fns'
import {
    createParser,
    parseAsInteger,
    parseAsString,
    useQueryState,
    useQueryStates,
} from 'nuqs'

import ListPage from '@/components/ui/ListPage'
import { PageToolbar } from '@/components/ui/PageToolbar'
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/Select'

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

/** `YYYY-MM-DD`; anything else in the URL is no date. */
const parseAsDay = createParser<string>({
    parse: value =>
        /^\d{4}-\d{2}-\d{2}$/.test(value) && isValid(parseISO(value))
            ? value
            : null,
    serialize: String,
})

const AdminAuditLog = () => {
    const { t, i18n } = useLingui()
    const { page, setPage } = usePagination()
    const [area, setArea] = useQueryState(
        'area',
        parseAsString.withDefault('all')
    )

    const [records, setRecords] = useQueryStates({
        user: parseAsInteger,
        server: parseAsInteger,
        since: parseAsDay,
        until: parseAsDay,
    })
    const { user, server, since, until } = records
    const { data: userRecord } = useUser(user)
    const { data: serverRecord } = useServer(server)
    const canReadUsers = useAdminPermission('users.read')
    const canReadServers = useAdminPermission('servers.read')

    // `filters`, not `filter`: withQueryBuilderParams reads the plural key.
    const filters: AuditListParams['filters'] = {
        ...(area !== 'all' && { area }),
        ...(user !== null && { actor_id: user }),
        ...(server !== null && {
            subject_id: server,
            subject_type: SERVER_SUBJECT_TYPE,
        }),
        ...(since && { since: startOfDay(parseISO(since)).toISOString() }),
        ...(until && { until: endOfDay(parseISO(until)).toISOString() }),
    }
    const isUnfiltered = Object.keys(filters).length === 0

    const { data, isLoading, isError, refetch } = useQuery(
        adminAuditQueries.list({ page, ...(!isUnfiltered && { filters }) })
    )

    // A narrower filter can leave the reader on a page that no longer exists.
    const filterBy = (values: Partial<typeof records>) => {
        void setRecords(values)
        void setPage(1)
    }

    // One column of events, narrower than the content area (Audit board).
    return (
        <div className={'mx-auto flex w-full max-w-[880px] flex-col gap-5'}>
            <ListPage
                title={<Trans>Audit log</Trans>}
                count={isUnfiltered ? data?.pagination.total : undefined}
                isLoading={!data && !isError}
                empty={{ illustration: 'log', title: t`No activity` }}
            >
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
                                <SelectItem
                                    key={option.value}
                                    value={option.value}
                                >
                                    {i18n._(option.label)}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                    {canReadUsers && (
                        <RecordFilter
                            title={t`User`}
                            searchPlaceholder={t`Search users`}
                            queryKey='users'
                            fetcher={(search, perPage) =>
                                getUsers({ perPage, filters: { '*': search } })
                            }
                            detail={record => record.email}
                            value={user}
                            selected={userRecord?.name}
                            onChange={id => filterBy({ user: id })}
                        />
                    )}
                    {canReadServers && (
                        <RecordFilter
                            title={t`Server`}
                            searchPlaceholder={t`Search servers`}
                            queryKey='servers'
                            fetcher={(search, perPage) =>
                                getServers({
                                    perPage,
                                    filters: { '*': search },
                                })
                            }
                            detail={record =>
                                record.match
                                    ? matchLabel(record.match)
                                    : record.hostname
                            }
                            value={server}
                            selected={serverRecord?.name}
                            onChange={id => filterBy({ server: id })}
                        />
                    )}
                    <DateRangeFilter
                        since={since}
                        until={until}
                        onChange={filterBy}
                    />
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
            </ListPage>
        </div>
    )
}

export const Route = createLazyFileRoute('/_app/admin/_dashboard/audit-log')({
    component: AdminAuditLog,
})
