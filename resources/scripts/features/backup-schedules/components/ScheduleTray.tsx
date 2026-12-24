import { cn } from '@/utils'
import { isolate } from '@/utils/bidi.ts'
import { t } from '@lingui/core/macro'
import { Trans } from '@lingui/react/macro'
import { IconClock, IconLock } from '@tabler/icons-react'
import { useQuery } from '@tanstack/react-query'
import { useState } from 'react'

import useConfirmationStore from '@/components/ui/AlertDialog/use-confirmation-store.ts'
import { Badge, Tag } from '@/components/ui/Badge'
import { Button } from '@/components/ui/Button'
import {
    Card,
    CardContent,
    CardFooter,
    CardHeader,
    CardRow,
    CardTitle,
} from '@/components/ui/Card'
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
import {
    describeCadence,
    describeKeep,
    formatRunTime,
    formatUtcTime,
    isAwayFromUtc,
} from '../cadence.ts'
import ScheduleDialog, { type ScheduleDialogTarget } from './ScheduleDialog.tsx'
import ScheduleMark from './ScheduleMark.tsx'

/** A switched-off schedule is paused; a policy the client turned off is off. */
const nextRun = (row: ScheduleRow) => {
    if (!row.isEnabled) return isPolicy(row) ? t`Off` : t`Paused`

    return row.nextRunAt ? formatRunTime(row.nextRunAt) : t`Not scheduled`
}

const switchLabel = (row: ScheduleRow) => {
    const name = isolate(row.name)

    if (isPolicy(row)) {
        return row.isEnabled ? t`Turn off ${name}` : t`Turn on ${name}`
    }

    return row.isEnabled ? t`Pause ${name}` : t`Resume ${name}`
}

/** Which clock the rows go by. */
const TimeZoneNote = () => (
    <p>
        {isAwayFromUtc() ? (
            <Trans>Schedules in UTC, next run in your time</Trans>
        ) : (
            <Trans>Times in UTC</Trans>
        )}
    </p>
)

/** A policy the administrator locked: no switch, no menu, a lock that says so. */
const LockMark = () => (
    <Tooltip>
        <TooltipTrigger asChild>
            <span
                role='img'
                aria-label={t`Set by your administrator`}
                className='text-faint -mr-2 ml-auto grid size-7 place-items-center'
            >
                <IconLock className='size-[15px]' stroke={2} />
            </span>
        </TooltipTrigger>
        <TooltipContent>
            <Trans>Set by your administrator</Trans>
        </TooltipContent>
    </Tooltip>
)

interface Props {
    serverUuid: string
}

/** The tray while it loads, with everything around its rows already in place. */
export const ScheduleTraySkeleton = () => (
    <Card>
        <CardHeader>
            <CardTitle>
                <Trans>Schedules</Trans>
            </CardTitle>
        </CardHeader>
        <CardContent variant='rows'>
            {[0, 1, 2].map(index => (
                <CardRow key={index} className='min-h-12'>
                    <Skeleton className='h-4 w-48' />
                    <Skeleton className='h-4 w-24' />
                </CardRow>
            ))}
        </CardContent>
        <CardFooter>
            <TimeZoneNote />
            <Skeleton className='h-7 w-28' />
        </CardFooter>
    </Card>
)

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
                        ? t`Couldn’t turn the schedule on.`
                        : t`Couldn’t turn the schedule off.`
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
                title: t`Back on the policy’s schedule`,
                type: 'success',
            })
        } catch (e) {
            toast.add({
                title: errorMessage(e, t`Couldn’t reset the schedule.`),
                type: 'error',
            })
        }
    }

    const remove = async (row: ScheduleRow) => {
        const name = isolate(row.name)
        const confirmed = await confirm({
            title: t`Delete ${name}?`,
            description: t`Backups it already made stay until you delete them, and still count toward the backup limit.`,
            confirmText: t`Delete schedule`,
            confirmButton: { variant: 'destructive' },
            action: () => deleteSchedule(serverUuid, row.uuid),
            actionError: t`Couldn’t delete the schedule.`,
        })

        if (!confirmed) return

        toast.add({ title: t`Schedule deleted`, type: 'success' })
        await refetch()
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
                    {isPolicy(row) && (
                        <Tag>
                            <Trans>Policy</Trans>
                        </Tag>
                    )}
                    {row.isChanged && (
                        <Badge variant='warning'>
                            <Trans>Changed</Trans>
                        </Badge>
                    )}
                </span>
            ),
        },
        {
            key: 'runs',
            header: t`Runs`,
            className: 'whitespace-nowrap tabular-nums',
            cell: describeCadence,
        },
        {
            key: 'keeps',
            phone: 'labeled',
            header: t`Keeps`,
            className: 'whitespace-nowrap tabular-nums',
            cell: row => describeKeep(row.keep),
        },
        {
            key: 'next',
            phone: 'labeled',
            header: t`Next run`,
            className: 'whitespace-nowrap tabular-nums',
            cell: row => (
                <span
                    className={cn(!row.isEnabled && 'text-faint')}
                    title={
                        row.isEnabled && row.nextRunAt && isAwayFromUtc()
                            ? formatUtcTime(row.nextRunAt)
                            : undefined
                    }
                >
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
                                <Trans>Edit</Trans>
                            </DropdownMenuItem>
                            {row.isChanged && (
                                <DropdownMenuItem onClick={() => reset(row)}>
                                    <Trans>Reset to policy</Trans>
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
                            <Trans>Edit</Trans>
                        </DropdownMenuItem>
                        <DropdownMenuSeparator />
                        <DropdownMenuItem
                            variant='destructive'
                            onClick={() => remove(row)}
                        >
                            <Trans>Delete</Trans>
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

    if (isLoading || !data) return <ScheduleTraySkeleton />

    const isEmpty = data.rows.length === 0

    return (
        <>
            {/* On a phone the backups come first when there is nothing here,
                and this is one line under them. */}
            {isEmpty && (
                <Card className={'order-last sm:hidden'}>
                    <CardContent variant='rows'>
                        <CardRow>
                            <span className='text-muted-foreground'>
                                <Trans>No schedules</Trans>
                            </span>
                            {canManage && (
                                <Button
                                    variant='outline'
                                    size='sm'
                                    onClick={() => setTarget({ mode: 'new' })}
                                >
                                    <Trans>New schedule</Trans>
                                </Button>
                            )}
                        </CardRow>
                    </CardContent>
                </Card>
            )}
            <Card className={cn(isEmpty && 'max-sm:hidden')}>
                <CardTable
                    stackOnPhone
                    title={t`Schedules`}
                    caption={t`Backup schedules`}
                    rows={data.rows}
                    rowKey={row => row.uuid}
                    columns={columns}
                    empty={
                        <SimpleEmptyState
                            illustration='none'
                            icon={IconClock}
                            title={t`No schedules`}
                            description={
                                canManage
                                    ? t`Add one to back up this server automatically.`
                                    : undefined
                            }
                        />
                    }
                    footer={
                        <>
                            {data.rows.length > 0 && <TimeZoneNote />}
                            {canManage && (
                                <Button
                                    variant='outline'
                                    size='sm'
                                    onClick={() => setTarget({ mode: 'new' })}
                                >
                                    <Trans>New schedule</Trans>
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
