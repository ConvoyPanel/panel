import { cn } from '@/utils'
import { handleFormErrors } from '@/utils/http.ts'
import { zodResolver } from '@hookform/resolvers/zod'
import { t } from '@lingui/core/macro'
import { Trans } from '@lingui/react/macro'
import { useEffect, useRef } from 'react'
import { type Resolver, useForm, useWatch } from 'react-hook-form'
import { z } from 'zod'

import { Button } from '@/components/ui/Button'
import { Form, FormButton } from '@/components/ui/Form'
import { InputForm } from '@/components/ui/Forms'
import { LinearProgressBar } from '@/components/ui/Progress'
import {
    ResponsiveDialog,
    ResponsiveDialogBody,
    ResponsiveDialogClose,
    ResponsiveDialogContent,
    ResponsiveDialogFooter,
    ResponsiveDialogHeader,
    ResponsiveDialogTitle,
} from '@/components/ui/ResponsiveDialog'
import { toast } from '@/components/ui/Toast'

import {
    type ScheduleRow,
    type ServerSchedules,
    committedWithout,
    createSchedule,
    errorMessage,
    replaceRow,
    updatePolicy,
    updateSchedule,
} from '../api.ts'
import {
    backupModes,
    cadenceDefaults,
    cadenceShape,
    cadenceToForm,
    compressionTypes,
    refineCadence,
    toCadencePayload,
} from '../schema.ts'
import { AdvancedFields, CadenceFields } from './CadenceFields.tsx'

const scheduleSchema = z
    .object({
        name: z
            .string()
            .trim()
            .min(1, { error: () => t`Required` })
            .max(40, { error: () => t`Must be at most 40 characters` }),
        ...cadenceShape,
        mode: z.enum(backupModes),
        compressionType: z.enum(compressionTypes),
    })
    .superRefine(refineCadence)

// A policy's name, mode and compression are the administrator's; a client
// may move its time and keep count, nothing else.
const policySchema = z.object(cadenceShape).superRefine(refineCadence)

type ScheduleForm = z.input<typeof scheduleSchema>

const defaults: ScheduleForm = {
    name: '',
    ...cadenceDefaults,
    mode: 'snapshot',
    compressionType: 'zstd',
}

/** A new schedule keeps a week of backups, or as many as still fit. */
const newSchedule = (schedules: ServerSchedules): ScheduleForm => ({
    ...defaults,
    keep:
        schedules.limit < 0
            ? defaults.keep
            : Math.max(
                  1,
                  Math.min(
                      Number(defaults.keep),
                      schedules.limit - schedules.committed
                  )
              ),
})

const toForm = (row: ScheduleRow): ScheduleForm => ({
    name: row.name,
    ...cadenceToForm(row),
    mode: row.mode,
    compressionType: row.compressionType,
})

export type ScheduleDialogTarget =
    | { mode: 'new' }
    | { mode: 'edit'; row: ScheduleRow }

interface LimitProps {
    schedules: ServerSchedules
    row?: ScheduleRow
}

/**
 * What the schedule will hold of the server's backup limit: what the rest of
 * the server already holds, and this schedule's keep drawn on after it. Over
 * the limit, the total turns red; the API refuses it either way.
 */
const LimitMeter = ({ schedules, row }: LimitProps) => {
    const keep = Number(useWatch({ name: 'keep' })) || 0
    const { limit } = schedules

    // No limit, nothing to measure against.
    if (limit < 0) return null

    const held = committedWithout(schedules, row)
    const total = held + keep
    const isOver = total > limit
    const percent = (n: number) => (limit > 0 ? (n / limit) * 100 : 100)

    return (
        <div className='bg-card shadow-card flex flex-col gap-2 rounded-[8px] px-3 pt-2.5 pb-3'>
            <div className='text-hint flex items-baseline justify-between gap-2'>
                <span className='text-muted-foreground'>
                    <Trans>Backup limit</Trans>
                </span>
                <span className='tabular-nums'>
                    <span className='text-faint'>+{keep}</span>{' '}
                    <span
                        className={cn(
                            'text-foreground font-medium',
                            isOver && 'text-danger-text'
                        )}
                    >
                        <Trans>
                            {total} of {limit}
                        </Trans>
                    </span>
                </span>
            </div>
            <LinearProgressBar
                value={percent(Math.min(held, limit))}
                projectedValue={percent(total)}
                aria-label={t`Backup limit: ${total} of ${limit}`}
                indicatorClassName={isOver ? 'bg-danger' : 'bg-chart-cpu'}
            />
            {held >= limit && (
                <p className='text-hint text-muted-foreground'>
                    <Trans>
                        Delete a backup or ask your provider for more.
                    </Trans>
                </p>
            )}
        </div>
    )
}

interface Props {
    serverUuid: string
    schedules: ServerSchedules
    target: ScheduleDialogTarget | null
    close: () => void
}

/**
 * New schedule, editing one, or a client's change to a policy (New schedule
 * board). A policy shows its timing and keep count only.
 */
const ScheduleDialog = ({ serverUuid, schedules, target, close }: Props) => {
    // Kept past close, so the dialog doesn't change shape while it fades out.
    const shown = useRef(target)
    if (target) shown.current = target
    const current = target ?? shown.current

    const row = current?.mode === 'edit' ? current.row : undefined
    const isPolicy = row?.kind === 'policy'

    const form = useForm<ScheduleForm>({
        // The policy schema checks a subset of the same fields.
        resolver: zodResolver(
            isPolicy ? policySchema : scheduleSchema
        ) as unknown as Resolver<ScheduleForm>,
        defaultValues: defaults,
    })

    useEffect(() => {
        if (!target) return

        form.reset(
            target.mode === 'edit' ? toForm(target.row) : newSchedule(schedules)
        )
        // Only when it opens: a refetch must not undo what somebody typed.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [target, form])

    const submit = async (values: ScheduleForm) => {
        const cadence = toCadencePayload(values)

        try {
            const next = isPolicy
                ? await updatePolicy(serverUuid, row!.uuid, cadence)
                : row
                  ? await updateSchedule(serverUuid, row.uuid, {
                        name: values.name,
                        ...cadence,
                        mode: values.mode,
                        compression_type: values.compressionType,
                    })
                  : await createSchedule(serverUuid, {
                        name: values.name,
                        ...cadence,
                        mode: values.mode,
                        compression_type: values.compressionType,
                    })

            await replaceRow(serverUuid, next)
            close()
            toast.add({
                title: row ? t`Schedule saved` : t`Schedule created`,
                type: 'success',
            })
        } catch (e) {
            if (!handleFormErrors(e, form.setError)) {
                toast.add({
                    title: errorMessage(
                        e,
                        row
                            ? t`Couldn’t save the schedule.`
                            : t`Couldn’t create the schedule.`
                    ),
                    type: 'error',
                })
            }
        }
    }

    const title = !row
        ? t`New schedule`
        : isPolicy
          ? row.name
          : t`Edit schedule`

    return (
        <ResponsiveDialog
            open={target !== null}
            onOpenChange={open => !open && close()}
        >
            <ResponsiveDialogContent>
                <ResponsiveDialogHeader>
                    <ResponsiveDialogTitle>{title}</ResponsiveDialogTitle>
                </ResponsiveDialogHeader>
                <Form {...form}>
                    <form onSubmit={form.handleSubmit(submit)}>
                        <ResponsiveDialogBody className='space-y-4'>
                            {!isPolicy && (
                                // Password managers read "name" as a person's.
                                <InputForm
                                    name='name'
                                    label={t`Name`}
                                    autoComplete='off'
                                    data-1p-ignore
                                    data-lpignore='true'
                                    data-bwignore
                                    data-form-type='other'
                                />
                            )}
                            <CadenceFields />
                            <LimitMeter schedules={schedules} row={row} />
                            {!isPolicy && (
                                <AdvancedFields
                                    canCompress={schedules.canCompress}
                                />
                            )}
                        </ResponsiveDialogBody>
                        <ResponsiveDialogFooter className='mt-4'>
                            <ResponsiveDialogClose
                                render={
                                    <Button variant='ghost' type='button'>
                                        <Trans>Cancel</Trans>
                                    </Button>
                                }
                            />
                            <FormButton>
                                {row ? t`Save` : t`Create schedule`}
                            </FormButton>
                        </ResponsiveDialogFooter>
                    </form>
                </Form>
            </ResponsiveDialogContent>
        </ResponsiveDialog>
    )
}

export default ScheduleDialog
