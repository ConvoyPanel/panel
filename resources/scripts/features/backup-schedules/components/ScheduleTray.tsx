import { cn } from '@/utils'
import { isolate } from '@/utils/bidi.ts'
import { IconClock, IconLock } from '@tabler/icons-react'
import { useQuery } from '@tanstack/react-query'
import { useState } from 'react'

import useConfirmationStore from '@/components/ui/AlertDialog/use-confirmation-store.ts'
import { Badge, Tag } from '@/components/ui/Badge'
import { Button } from '@/components/ui/Button'
import { Card, CardContent, CardRow } from '@/components/ui/Card'
import { CardTable, type CardTableColumn } from '@/components/ui/CardTable'
import {
    DropdownMenuItem,
    DropdownMenuSeparator,
} from '@/components/ui/DropdownMenu'
import {
    CollectionErrorState,
    SimpleEmptyState,
} from '@/components/ui/EmptyStates'
import Skeleton from '@/components/ui/Skeleton.tsx'
import { Switch } from '@/components/ui/Switch'
import Actions from '@/components/ui/Table/Actions.tsx'
import { toast } from '@/components/ui/Toast'
import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from '@/components/ui/Tooltip'

import {
    type ScheduleRow,
    deleteSchedule,
    errorMessage,
    isLocked,
    isPolicy,
    replaceRow,
    resetPolicy,
    scheduleQueries,
    updatePolicy,
    updateSchedule,
} from '../api.ts'
import { describeCadence, describeKeep, formatRunTime } from '../cadence.ts'
import ScheduleDialog, { type ScheduleDialogTarget } from './ScheduleDialog.tsx'
import ScheduleMark from './ScheduleMark.tsx'

/** A switched-off schedule is paused; a policy the client turned off is off. */
const nextRun = (row: ScheduleRow) => {
    if (!row.isEnabled) return isPolicy(row) ? 'Off' : 'Paused'

    return row.nextRunAt ? formatRunTime(row.nextRunAt) : 'Not scheduled'
}

const switchLabel = (row: ScheduleRow) =>
    isPolicy(row)
        ? `${row.isEnabled ? 'Turn off' : 'Turn on'} ${row.name}`
        : `${row.isEnabled ? 'Pause' : 'Resume'} ${row.name}`

/** A policy the administrator locked: no switch, no menu, a lock that says so. */
const LockMark = () => (
    <Tooltip>
        <TooltipTrigger asChild>
            <span
                role='img'
                aria-label='Set by your administrator'
                className='text-faint -mr-2 ml-auto grid size-7 place-items-center'
            >
                <IconLock className='size-[15px]' stroke={2} />
            </span>
        </TooltipTrigger>
        <TooltipContent>Set by your administrator</TooltipContent>
    </Tooltip>
)

interface Props {
    serverUuid: string
}

/**
 * The server's schedules above its backups: the administrator's policies
 * first, then its own (Backups board). What a client may do with a policy is
 * what the administrator allowed on it.
 */
const ScheduleTray = ({ serverUuid }: Props) => {
    const { data, isLoading, isError, error, refetch } = useQuery(
        scheduleQueries.list(serverUuid)
    )
    const [target, setTarget] = useState<ScheduleDialogTarget | null>(null)
    const [pending, setPending] = useState<string | null>(null)
    const confirm = useConfirmationStore(state => state.confirm)

    const toggle = async (row: ScheduleRow, isEnabled: boolean) => {
        setPending(row.uuid)

        try {
            const body = { is_enabled: isEnabled }
            const next = isPolicy(row)
                ? await updatePolicy(serverUuid, row.uuid, body)
                : await updateSchedule(serverUuid, row.uuid, body)

            await replaceRow(serverUuid, next)
        } catch (e) {
            toast.add({
                title: errorMessage(
                    e,
                    isEnabled
                        ? 'Couldn’t turn the schedule on.'
                        : 'Couldn’t turn the schedule off.'
                ),
                type: 'error',
            })
        } finally {
            setPending(null)
        }
    }

    const reset = async (row: ScheduleRow) => {
        try {
            await replaceRow(
                serverUuid,
                await resetPolicy(serverUuid, row.uuid)
            )
            toast.add({
                title: 'Back on the policy’s schedule',
                type: 'success',
            })
        } catch (e) {
            toast.add({
                title: errorMessage(e, 'Couldn’t reset the schedule.'),
                type: 'error',
            })
        }
    }

    const remove = async (row: ScheduleRow) => {
        const confirmed = await confirm({
            title: `Delete ${isolate(row.name)}?`,
            description:
                'Backups it already made stay until you delete them, and still count toward the backup limit.',
            confirmText: 'Delete schedule',
            confirmButton: { variant: 'destructive' },
        })

        if (!confirmed) return

        try {
            await deleteSchedule(serverUuid, row.uuid)
            await refetch()
            toast.add({ title: 'Schedule deleted', type: 'success' })
        } catch (e) {
            toast.add({
                title: errorMessage(e, 'Couldn’t delete the schedule.'),
                type: 'error',
            })
        }
    }

    const canManage = data?.canManage ?? false

    const columns: CardTableColumn<ScheduleRow>[] = [
        {
            key: 'name',
            fill: true,
            className: 'max-w-0 min-w-56',
            cell: row => (
                <span className='flex min-w-0 items-center gap-2.5'>
                    <ScheduleMark kind={row.kind} />
                    <span className='text-foreground truncate font-medium'>
                        {row.name}
                    </span>
                    {isPolicy(row) && <Tag>Policy</Tag>}
                    {row.isChanged && <Badge variant='warning'>Changed</Badge>}
                </span>
            ),
        },
        {
            key: 'runs',
            header: 'Runs',
            className: 'whitespace-nowrap tabular-nums',
            cell: describeCadence,
        },
        {
            key: 'keeps',
            header: 'Keeps',
            className: 'whitespace-nowrap tabular-nums',
            cell: row => describeKeep(row.keep),
        },
        {
            key: 'next',
            header: 'Next run',
            className: 'whitespace-nowrap tabular-nums',
            cell: row => (
                <span className={cn(!row.isEnabled && 'text-faint')}>
                    {nextRun(row)}
                </span>
            ),
        },
        {
            key: 'switch',
            cell: row =>
                canManage && (!isPolicy(row) || row.canDisable) ? (
                    <Switch
                        checked={row.isEnabled}
                        disabled={pending === row.uuid}
                        onCheckedChange={checked => toggle(row, checked)}
                        aria-label={switchLabel(row)}
                        className='align-middle'
                    />
                ) : null,
        },
        {
            key: 'actions',
            align: 'right',
            cell: row => {
                if (isLocked(row)) return <LockMark />
                if (!canManage) return null

                if (isPolicy(row)) {
                    if (!row.canChange) return null

                    return (
                        <Actions>
                            <DropdownMenuItem
                                onClick={() => setTarget({ mode: 'edit', row })}
                            >
                                Edit
                            </DropdownMenuItem>
                            {row.isChanged && (
                                <DropdownMenuItem onClick={() => reset(row)}>
                                    Reset to policy
                                </DropdownMenuItem>
                            )}
                        </Actions>
                    )
                }

                return (
                    <Actions>
                        <DropdownMenuItem
                            onClick={() => setTarget({ mode: 'edit', row })}
                        >
                            Edit
                        </DropdownMenuItem>
                        <DropdownMenuSeparator />
                        <DropdownMenuItem
                            variant='destructive'
                            onClick={() => remove(row)}
                        >
                            Delete
                        </DropdownMenuItem>
                    </Actions>
                )
            },
        },
    ]

    if (isError && !data) {
        return (
            <Card>
                <CardContent>
                    <CollectionErrorState error={error} onRetry={refetch} />
                </CardContent>
            </Card>
        )
    }

    if (isLoading || !data) {
        return (
            <Card>
                <CardContent variant='rows'>
                    <CardRow className='min-h-12'>
                        <Skeleton className='h-5 w-full' />
                    </CardRow>
                </CardContent>
            </Card>
        )
    }

    return (
        <>
            <Card>
                <CardTable
                    title='Schedules'
                    caption='Backup schedules'
                    rows={data.rows}
                    rowKey={row => row.uuid}
                    columns={columns}
                    empty={
                        <SimpleEmptyState
                            illustration='none'
                            icon={IconClock}
                            title='No schedules'
                            description={
                                canManage
                                    ? 'Add one to back up this server automatically.'
                                    : undefined
                            }
                        />
                    }
                    footer={
                        <>
                            <p>Times in UTC</p>
                            {canManage && (
                                <Button
                                    variant='outline'
                                    size='sm'
                                    onClick={() => setTarget({ mode: 'new' })}
                                >
                                    New schedule
                                </Button>
                            )}
                        </>
                    }
                />
            </Card>
            <ScheduleDialog
                serverUuid={serverUuid}
                schedules={data}
                target={target}
                close={() => setTarget(null)}
            />
        </>
    )
}

export default ScheduleTray
