import { listSeparator } from '@/utils/list.ts'
import { i18n } from '@lingui/core'
import { msg, plural, selectOrdinal, t } from '@lingui/core/macro'
import { isThisYear, isToday, isTomorrow, isYesterday } from 'date-fns'

/**
 * Saying when a backup schedule or policy runs, in words.
 *
 * A cadence is in UTC, because that is what the panel stores and runs it on:
 * in the viewer's zone it would read "03:00" in one tab and "04:00" in
 * another, and move twice a year. The moment it runs next is one point in
 * time, so that is in the viewer's zone, like every other date in the panel.
 */

export type BackupFrequency = App.Enums.Server.Backup.BackupFrequency

export interface Cadence {
    frequency: BackupFrequency
    /** ISO weekdays, 1 (Monday) to 7, for a weekly cadence. */
    weekdays: number[]
    dayOfMonth: number | null
    /** HH:MM, UTC. */
    time: string
}

/** ISO weekday order: index 0 is Monday. */
export const WEEKDAYS = [
    { value: 1, plural: msg`Mondays` },
    { value: 2, plural: msg`Tuesdays` },
    { value: 3, plural: msg`Wednesdays` },
    { value: 4, plural: msg`Thursdays` },
    { value: 5, plural: msg`Fridays` },
    { value: 6, plural: msg`Saturdays` },
    { value: 7, plural: msg`Sundays` },
] as const

/** An ISO weekday's short name, "Mon" for 1. January 1, 2024 was a Monday. */
export const shortWeekday = (weekday: number): string =>
    i18n.date(new Date(Date.UTC(2024, 0, weekday)), {
        weekday: 'short',
        timeZone: 'UTC',
    })

export const ordinal = (day: number): string =>
    selectOrdinal(day, { one: '#st', two: '#nd', few: '#rd', other: '#th' })

const sameDays = (a: number[], b: number[]) =>
    a.length === b.length && a.every(day => b.includes(day))

const describeSingleDay = (weekday: number, time: string): string => {
    switch (weekday) {
        case 1:
            return t`Mondays at ${time}`
        case 2:
            return t`Tuesdays at ${time}`
        case 3:
            return t`Wednesdays at ${time}`
        case 4:
            return t`Thursdays at ${time}`
        case 5:
            return t`Fridays at ${time}`
        case 6:
            return t`Saturdays at ${time}`
        default:
            return t`Sundays at ${time}`
    }
}

const describeWeekly = (weekdays: number[], time: string): string => {
    const sorted = [...weekdays].sort((a, b) => a - b)

    if (sorted.length === 7) return t`Daily at ${time}`
    if (sameDays(sorted, [1, 2, 3, 4, 5])) return t`Weekdays at ${time}`
    if (sameDays(sorted, [6, 7])) return t`Weekends at ${time}`
    if (sorted.length === 1) return describeSingleDay(sorted[0], time)

    const days = sorted.map(shortWeekday).join(listSeparator())

    return t`${days} at ${time}`
}

/** "Daily at 03:00", "Sundays at 04:30", "1st of the month at 05:00". */
export const describeCadence = (cadence: Cadence): string => {
    const { time } = cadence

    switch (cadence.frequency) {
        case 'daily':
            return t`Daily at ${time}`
        case 'weekly':
            return describeWeekly(cadence.weekdays, time)
        case 'monthly':
            return selectOrdinal(
                { day: cadence.dayOfMonth ?? 1 },
                {
                    one: `#st of the month at ${time}`,
                    two: `#nd of the month at ${time}`,
                    few: `#rd of the month at ${time}`,
                    other: `#th of the month at ${time}`,
                }
            )
    }
}

export const describeKeep = (keep: number): string =>
    plural(keep, { one: '# backup', other: '# backups' })

const pad = (n: number) => String(n).padStart(2, '0')

const timeOf = (date: Date) =>
    `${pad(date.getHours())}:${pad(date.getMinutes())}`

/**
 * When it runs, in the viewer's zone: "Today, 03:00", "Tomorrow, 03:00",
 * "Sun, Dec 13, 04:30", or "Sun, Dec 13, 2027, 04:30" once it is not this
 * year.
 */
export const formatRunTime = (date: Date): string => {
    const time = timeOf(date)

    if (isToday(date)) return t`Today, ${time}`
    if (isTomorrow(date)) return t`Tomorrow, ${time}`
    if (isYesterday(date)) return t`Yesterday, ${time}`

    const day = i18n.date(date, {
        weekday: 'short',
        month: 'short',
        day: 'numeric',
        year: isThisYear(date) ? undefined : 'numeric',
    })

    return [day, time].join(', ')
}

/** The same moment as the schedule has it: "Sun, Dec 13, 04:30 UTC". */
export const formatUtcTime = (date: Date): string => {
    const day = i18n.date(date, {
        weekday: 'short',
        month: 'short',
        day: 'numeric',
        timeZone: 'UTC',
    })
    const time = `${pad(date.getUTCHours())}:${pad(date.getUTCMinutes())}`

    return [day, `${time} UTC`].join(', ')
}

/** Whether the viewer's clock differs from UTC, which every cadence is in. */
export const isAwayFromUtc = () => new Date().getTimezoneOffset() !== 0

/**
 * What a cadence's time is on the viewer's clock today, or null when it isn't
 * a time yet or reads the same. `dayShift` is 1 when it is already the next
 * day there, and -1 when it is still the day before.
 */
export const toLocalTime = (
    time: string
): { time: string; dayShift: number } | null => {
    const match = /^(\d{1,2}):(\d{2})$/.exec(time.trim())
    if (!match || Number(match[1]) > 23 || Number(match[2]) > 59) return null

    const date = new Date()
    date.setUTCHours(Number(match[1]), Number(match[2]), 0, 0)
    if (date.getTimezoneOffset() === 0) return null

    // -6 and 6 are Saturday and Sunday beside each other.
    const days = date.getDay() - date.getUTCDay()

    return {
        time: timeOf(date),
        dayShift: Math.abs(days) > 1 ? -Math.sign(days) : days,
    }
}
