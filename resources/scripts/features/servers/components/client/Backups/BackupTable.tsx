import BackupStatus from '@/features/servers/components/client/Backups/BackupStatus.tsx'
import type { Backup, PaginatedBackups } from '@/features/servers/types.ts'
import { IconLock } from '@tabler/icons-react'
import { ColumnDef } from '@tanstack/react-table'
import byteSize from 'byte-size'
import { format, isThisYear, isToday, isYesterday } from 'date-fns'
import type { ReactNode } from 'react'

import { DataTable } from '@/components/ui/DataTable'

const formatBytes = (bytes: number) => {
    const { value, unit } = byteSize(bytes, { units: 'iec', precision: 1 })

    return `${value} ${unit}`
}

/** "Today, 03:00", "Yesterday, 03:00", "Dec 3, 03:00", "Dec 3, 2025". */
const formatCreated = (date: Date) => {
    const time = format(date, 'HH:mm')

    if (isToday(date)) return `Today, ${time}`
    if (isYesterday(date)) return `Yesterday, ${time}`
    if (isThisYear(date)) return `${format(date, 'MMM d')}, ${time}`

    return format(date, 'MMM d, yyyy')
}

// The board's columns plus each cell's 16px of padding, summing to the tray's
// 1120px so they land where the board puts them (Server backups board). Created also takes the room
// of the row menu the board shows, which has nothing to offer yet.
const columns: ColumnDef<Backup>[] = [
    {
        id: 'name',
        header: 'Name',
        size: 300,
        meta: { skeletonWidth: '8rem' },
        cell: ({ row }) => (
            <span className='flex min-w-0 items-center gap-2'>
                <span className='text-foreground truncate font-medium'>
                    {row.original.name}
                </span>
                {row.original.isLocked && (
                    <span title='Locked' className='text-faint flex shrink-0'>
                        <IconLock className='size-3.5' aria-hidden />
                        <span className='sr-only'>Locked</span>
                    </span>
                )}
            </span>
        ),
    },
    {
        id: 'status',
        header: 'Status',
        size: 339,
        meta: { skeletonWidth: '4rem' },
        cell: ({ row }) => <BackupStatus backup={row.original} />,
    },
    {
        id: 'schedule',
        header: 'Schedule',
        size: 155,
        meta: { skeletonWidth: '4rem' },
        // A deleted schedule's backups keep their place but lose its name.
        cell: ({ row }) =>
            row.original.trigger === 'manual' ? (
                <span className='text-faint whitespace-nowrap'>Manual</span>
            ) : (
                <span className='text-muted-foreground block truncate whitespace-nowrap'>
                    {row.original.scheduleName ??
                        (row.original.trigger === 'policy'
                            ? 'Removed policy'
                            : 'Removed schedule')}
                </span>
            ),
    },
    {
        id: 'size',
        header: 'Size',
        size: 116,
        meta: { skeletonWidth: '3rem' },
        // A failed or unfinished backup has no file to measure.
        cell: ({ row }) =>
            row.original.errorCode === null && row.original.completedAt ? (
                <span className='text-muted-foreground whitespace-nowrap tabular-nums'>
                    {formatBytes(row.original.size)}
                </span>
            ) : null,
    },
    {
        id: 'created',
        header: 'Created',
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
    isPlaceholderData?: boolean
    isError?: boolean
    onRetry?: () => void
    /** Stands in for the table when the server has no backups yet. */
    emptyState?: ReactNode
}

/**
 * The server's backups as a tray: labels, rows, paging in the footer
 * (Backups board). No row menu: restoring and deleting have no client
 * functions yet.
 */
const BackupTable = ({
    data,
    page,
    onPageChange,
    isPlaceholderData,
    isError,
    onRetry,
    emptyState,
}: Props) => (
    <DataTable
        paginated
        data={data}
        columns={columns}
        page={page}
        setPage={onPageChange}
        perPage={data?.pagination.perPage}
        skeletonRows={4}
        isPlaceholderData={isPlaceholderData}
        isError={isError}
        onRetry={onRetry}
        emptyState={emptyState}
    />
)

export default BackupTable
