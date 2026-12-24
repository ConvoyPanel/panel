import type { AuditEntry, PaginatedAuditEntries } from '@/features/audit/api.ts'
import AuditEntryRow from '@/features/audit/components/AuditEntryRow.tsx'
import useListMemory from '@/hooks/use-list-memory.ts'
import { cn } from '@/utils'
import { useLingui } from '@lingui/react/macro'

import { Card, CardContent, CardRow } from '@/components/ui/Card'
import { PaginationFooter } from '@/components/ui/DataTable'
import {
    CollectionErrorState,
    SimpleEmptyState,
} from '@/components/ui/EmptyStates'
import Skeleton from '@/components/ui/Skeleton.tsx'

/** What the API puts on a page. */
const PER_PAGE = 50

interface Props {
    data: PaginatedAuditEntries | undefined
    isLoading: boolean
    isError: boolean
    onRetry: () => void
    page: number
    onPageChange: (page: number) => void
    showSubject?: boolean
    emptyTitle?: string
    emptyDescription?: string
}

/**
 * The list half of an activity view, shared by the server tab and the global admin log. Everything
 * that differs between the two — which query feeds it, whether the subject is worth naming — is a
 * prop, so the two views cannot drift apart visually.
 */
const AuditFeed = ({
    data,
    isLoading,
    isError,
    onRetry,
    page,
    onPageChange,
    showSubject = false,
    emptyTitle,
    emptyDescription,
}: Props) => {
    const { t } = useLingui()
    const remembered = useListMemory()

    // `isError && !data` rather than `isError`: a background refetch that fails should not throw
    // away a page the reader is already looking at.
    if (isError && !data) {
        return (
            <Card>
                <CardContent>
                    <CollectionErrorState onRetry={onRetry} />
                </CardContent>
            </Card>
        )
    }

    if (isLoading && !data) {
        const placeholders = Math.min(remembered || 5, PER_PAGE)

        return (
            <Card>
                <CardContent variant={'rows'}>
                    {Array.from({ length: placeholders }).map((_, index) => (
                        <CardRow key={index} className={'min-h-14'}>
                            <Skeleton className={'h-8 w-full'} />
                        </CardRow>
                    ))}
                </CardContent>
                <div inert className={'invisible empty:hidden'}>
                    <PaginationFooter
                        page={page}
                        perPage={PER_PAGE}
                        total={remembered ?? 0}
                        onPageChange={onPageChange}
                    />
                </div>
            </Card>
        )
    }

    // A feed with nothing in it at all is the page's empty state (ListPage).
    // This one is for a filter or a page that matched nothing, so it stays in
    // the tray under the toolbar.
    if (!data || data.items.length === 0) {
        return (
            <Card>
                <CardContent>
                    <SimpleEmptyState
                        illustration={'search'}
                        title={emptyTitle ?? t`No activity`}
                        description={emptyDescription}
                    />
                </CardContent>
            </Card>
        )
    }

    // One row per event in the white card, paging in the tray under it (Audit board).
    return (
        <Card>
            <CardContent
                variant={'rows'}
                role={'list'}
                className={cn(
                    // Dimmed rather than replaced while the next page loads, so the reader
                    // keeps their place instead of watching the list disappear.
                    isLoading && 'opacity-60 transition-opacity'
                )}
            >
                {data.items.map((entry: AuditEntry) => (
                    <AuditEntryRow
                        key={entry.id}
                        entry={entry}
                        showSubject={showSubject}
                    />
                ))}
            </CardContent>
            <PaginationFooter
                page={page}
                perPage={data.pagination.perPage}
                total={data.pagination.total}
                pageCount={data.pagination.totalPages}
                onPageChange={onPageChange}
            />
        </Card>
    )
}

export default AuditFeed
