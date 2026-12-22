import { t } from '@lingui/core/macro'
import { z } from 'zod'

import type { BackupFrequency, Cadence } from './cadence.ts'

/**
 * The form a schedule, a policy and a client's change to a policy share:
 * when it runs and how many it keeps. Field names are the form's camelCase;
 * {@link toCadencePayload} turns them into the API's snake_case body.
 */

export const backupModes = ['snapshot', 'suspend', 'kill'] as const
export const compressionTypes = ['none', 'lzo', 'gzip', 'zstd'] as const

const TIME = /^([01]\d|2[0-3]):[0-5]\d$/

export const cadenceShape = {
    frequency: z.enum(['daily', 'weekly', 'monthly']),
    weekdays: z.array(z.number().int().min(1).max(7)),
    // A select's value, so a string; the payload turns it into a number.
    dayOfMonth: z.string(),
    time: z
        .string()
        .regex(TIME, { error: () => t`Use 24-hour time, like 03:00` }),
    keep: z.coerce
        .number<string | number>()
        .int({ error: () => t`Whole backups only` })
        .min(1, { error: () => t`Keep at least 1` })
        .max(1000, { error: () => t`Keep at most 1000` }),
}

/** A weekly schedule with no days would never run. */
export const refineCadence = (
    value: { frequency: BackupFrequency; weekdays: number[] },
    ctx: z.RefinementCtx
) => {
    if (value.frequency === 'weekly' && value.weekdays.length === 0) {
        ctx.addIssue({
            code: 'custom',
            path: ['weekdays'],
            message: t`Pick at least one day`,
        })
    }
}

export interface CadenceFormValues {
    frequency: BackupFrequency
    weekdays: number[]
    dayOfMonth: string
    time: string
    keep: string | number
}

export const cadenceDefaults: CadenceFormValues = {
    frequency: 'daily',
    weekdays: [7],
    dayOfMonth: '1',
    time: '03:00',
    keep: 7,
}

/** A saved cadence as form values, for an edit dialog. */
export const cadenceToForm = (
    cadence: Cadence & { keep: number }
): CadenceFormValues => ({
    frequency: cadence.frequency,
    // Seeded even when unused, so switching to Weekly or Monthly mid-edit
    // starts somewhere sensible rather than empty.
    weekdays: cadence.weekdays.length > 0 ? cadence.weekdays : [7],
    dayOfMonth: String(cadence.dayOfMonth ?? 1),
    time: cadence.time,
    keep: cadence.keep,
})

export const toCadencePayload = (values: CadenceFormValues) => ({
    frequency: values.frequency,
    ...(values.frequency === 'weekly' && {
        weekdays: [...values.weekdays].sort((a, b) => a - b),
    }),
    ...(values.frequency === 'monthly' && {
        day_of_month: Number(values.dayOfMonth),
    }),
    time: values.time,
    keep: Number(values.keep),
})
