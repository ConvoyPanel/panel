import BackupStatus, {
    failureReason,
} from '@/features/servers/components/client/Backups/BackupStatus.tsx'
import type { Backup, PaginatedBackups } from '@/features/servers/types.ts'
import { t } from '@lingui/core/macro'
import { Trans } from '@lingui/react/macro'
import { IconLock } from '@tabler/icons-react'
import {
    ColumnDef,
    type OnChangeFn,
    type SortingState,
} from '@tanstack/react-table'
import byteSize from 'byte-size'
import { format, isThisYear, isToday, isYesterday } from 'date-fns'
import { type ReactNode, createContext, useContext } from 'react'

import { formatDayTime } from '@/lib/dates.ts'

import { Badge } from '@/components/ui/Badge'
import { DataTable } from '@/components/ui/DataTable'
import DataTableColumnHeader from '@/components/ui/DataTable/DataTableColumnHeader.tsx'
import { LinearProgressBar } from '@/components/ui/Progress'
import Actions, { actionsColumn } from '@/components/ui/Table/Actions.tsx'

const formatBytes = (bytes: number) => {
    const { value, unit } = byteSize(bytes, { units: 'iec', precision: 1 })

    return `${value} ${unit}`
}

/** "Today, 03:00", "Yesterday, 03:00", "Dec 3, 03:00", "Dec 3, 2025". */
const formatCreated = (date: Date) => {
    const time = format(date, 'HH:mm')

    if (isToday(date)) return t`Today, ${time}`
    if (isYesterday(date)) return t`Yesterday, ${time}`
    if (isThisYear(date)) return formatDayTime(date)

    return format(date, 'PP')
}

const BackupName = ({ backup }: { backup: Backup }) => (
    <span className='flex min-w-0 items-center gap-2'>
        <span className='text-foreground truncate font-medium'>
            <bdi>{backup.name}</bdi>
        </span>
        {backup.isLocked && (
            <span title={t`Locked`} className='text-faint flex shrink-0'>
                <IconLock className='size-3.5' aria-hidden />
                <span className='sr-only'>
                    <Trans>Locked</Trans>
                </span>
            </span>
        )}
    </span>
)

// A deleted schedule's backups keep their place but lose its name.
const scheduleLabel = (backup: Backup) =>
    backup.trigger === 'manual'
        ? t`Manual`
        : (backup.scheduleName ??
          (backup.trigger === 'policy'
              ? t`Removed policy`
              : t`Removed schedule`))

// A failed, unfinished or missing backup has no file to measure.
const hasFile = (backup: Backup) =>
    backup.errorCode === null &&
    backup.completedAt !== null &&
    !backup.isMissing

const BackupSize = ({ backup }: { backup: Backup }) => {
    const fullSize = formatBytes(backup.size)

    return (
        <span
            className='whitespace-nowrap tabular-nums'
            title={
                backup.addedSize === null ? undefined : t`Full size ${fullSize}`
            }
        >
            {formatBytes(backup.addedSize ?? backup.size)}
        </span>
    )
}

// The board's columns plus each cell's 16px of padding, summing to the tray's
// 1120px so they land where the board puts them (Server backups board). With a
// row menu, Created gives up the menu's 40px.
const columns: ColumnDef<Backup>[] = [
    {
        id: 'name',
        accessorKey: 'name',
        enableSorting: true,
        header: ({ column }) => (
            <DataTableColumnHeader column={column} title={t`Name`} />
        ),
        size: 300,
        meta: { skeletonWidth: '8rem' },
        cell: ({ row }) => <BackupName backup={row.original} />,
    },
    {
        id: 'status',
        header: () => <Trans>Status</Trans>,
        size: 339,
        meta: { skeletonWidth: '4rem' },
        cell: ({ row }) => <BackupStatus backup={row.original} />,
    },
    {
        id: 'schedule',
        header: () => <Trans>Schedule</Trans>,
        size: 155,
        meta: { skeletonWidth: '4rem' },
        cell: ({ row }) =>
            row.original.trigger === 'manual' ? (
                <span className='text-faint whitespace-nowrap'>
                    <Trans>Manual</Trans>
                </span>
            ) : (
                <span className='text-muted-foreground block truncate whitespace-nowrap'>
                    {scheduleLabel(row.original)}
                </span>
            ),
    },
    {
        id: 'size',
        accessorKey: 'size',
        enableSorting: true,
        header: ({ column }) => (
            <DataTableColumnHeader column={column} title={t`Size`} />
        ),
        size: 116,
        meta: { skeletonWidth: '3rem' },
        cell: ({ row }) =>
            hasFile(row.original) ? (
                <span className='text-muted-foreground'>
                    <BackupSize backup={row.original} />
                </span>
            ) : null,
    },
    {
        id: 'createdAt',
        accessorKey: 'createdAt',
        enableSorting: true,
        header: ({ column }) => (
            <DataTableColumnHeader column={column} title={t`Created`} />
        ),
        size: 210,
        meta: { skeletonWidth: '5rem' },
        cell: ({ row }) => (
            <time
                dateTime={row.original.createdAt.toISOString()}
                title={format(row.original.createdAt, 'PPpp')}
                className='text-muted-foreground whitespace-nowrap tabular-nums'
            >
                {formatCreated(row.original.createdAt)}
            </time>
        ),
    },
]

interface Props {
    data: PaginatedBackups | undefined
    page: number
    onPageChange: (page: number) => void
    sorting: SortingState
    onSortingChange: OnChangeFn<SortingState>
    isPlaceholderData?: boolean
    isError?: boolean
    onRetry?: () => void
    /** Stands in for the table when the server has no backups yet. */
    emptyState?: ReactNode
    /** The row menu's items. Left out, the rows have no menu. */
    renderActions?: (backup: Backup) => ReactNode
}

const RowActionsContext = createContext<
    ((backup: Backup) => ReactNode) | undefined
>(undefined)

const RowActions = ({ backup }: { backup: Backup }) =>
    useContext(RowActionsContext)?.(backup) ?? null

// Built once, with the items read from context. TanStack renders a cell
// function as a component, so a cell made fresh on each render would remount
// an open menu and close it.
const columnsWithActions: ColumnDef<Backup>[] = [
    ...columns.map(column =>
        column.id === 'createdAt' ? { ...column, size: 170 } : column
    ),
    actionsColumn<Backup>(({ row }) => <RowActions backup={row.original} />),
]

/**
 * One backup on a phone: the name, with a Failed badge beside it when it
 * failed, then status or failure reason, schedule, size and date on one muted
 * line, and the progress meter under them while it runs.
 */
const MobileRow = ({ backup }: { backup: Backup }) => {
    const actions = useContext(RowActionsContext)?.(backup)
    const isFailed = backup.errorCode !== null
    const isRunning = backup.completedAt === null && !isFailed
    const reason = failureReason(backup)

    return (
        <div role='listitem' className='flex items-center gap-3 py-3 pr-2 pl-4'>
            <div className='flex min-w-0 flex-1 flex-col gap-1'>
                <span className='flex min-w-0 items-center gap-2'>
                    <BackupName backup={backup} />
                    {isFailed && (
                        <Badge variant='danger'>
                            <Trans>Failed</Trans>
                        </Badge>
                    )}
                </span>
                <span className='text-hint text-muted-foreground flex flex-wrap items-center gap-x-3 gap-y-1'>
                    {isFailed ? (
                        reason && <span className='truncate'>{reason}</span>
                    ) : (
                        <BackupStatus backup={backup} bar={false} />
                    )}
                    {backup.trigger !== 'manual' && (
                        <span className='truncate'>
                            {scheduleLabel(backup)}
                        </span>
                    )}
                    {hasFile(backup) && <BackupSize backup={backup} />}
                    <time
                        dateTime={backup.createdAt.toISOString()}
                        className='tabular-nums'
                    >
                        {formatCreated(backup.createdAt)}
                    </time>
                </span>
                {isRunning && backup.progress !== null && (
                    <LinearProgressBar
                        value={backup.progress}
                        aria-label={t`Backup progress`}
                        className='mt-1'
                    />
                )}
            </div>
            {actions && <Actions>{actions}</Actions>}
        </div>
    )
}

/**
 * The server's backups as a tray: labels, rows, paging in the footer
 * (Backups board).
 */
const BackupTable = ({
    data,
    page,
    onPageChange,
    sorting,
    onSortingChange,
    isPlaceholderData,
    isError,
    onRetry,
    emptyState,
    renderActions,
}: Props) => (
    <RowActionsContext.Provider value={renderActions}>
        <DataTable
            paginated
            data={data}
            columns={renderActions ? columnsWithActions : columns}
            page={page}
            setPage={onPageChange}
            sorting={sorting}
            setSorting={onSortingChange}
            perPage={data?.pagination.perPage}
            skeletonRows={4}
            isPlaceholderData={isPlaceholderData}
            isError={isError}
            onRetry={onRetry}
            emptyState={emptyState}
            mobileRow={row => <MobileRow backup={row.original} />}
        />
    </RowActionsContext.Provider>
)

export default BackupTable
