/**
 * Saying when a backup schedule or policy runs, in words.
 *
 * Every time here is UTC, because that is what the panel stores and runs
 * them on: a schedule shown in the viewer's zone would read "03:00" in one
 * tab and "04:00" in another, and move twice a year. The lists say "Times in
 * UTC" once, under the rows.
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
    { value: 1, short: 'Mon', plural: 'Mondays' },
    { value: 2, short: 'Tue', plural: 'Tuesdays' },
    { value: 3, short: 'Wed', plural: 'Wednesdays' },
    { value: 4, short: 'Thu', plural: 'Thursdays' },
    { value: 5, short: 'Fri', plural: 'Fridays' },
    { value: 6, short: 'Sat', plural: 'Saturdays' },
    { value: 7, short: 'Sun', plural: 'Sundays' },
] as const

export const ordinal = (n: number): string => {
    const tens = n % 100
    if (tens >= 11 && tens <= 13) return `${n}th`

    switch (n % 10) {
        case 1:
            return `${n}st`
        case 2:
            return `${n}nd`
        case 3:
            return `${n}rd`
        default:
            return `${n}th`
    }
}

const sameDays = (a: number[], b: number[]) =>
    a.length === b.length && a.every(day => b.includes(day))

const describeDays = (weekdays: number[]): string => {
    const days = [...weekdays].sort((a, b) => a - b)

    if (days.length === 7) return 'Daily'
    if (sameDays(days, [1, 2, 3, 4, 5])) return 'Weekdays'
    if (sameDays(days, [6, 7])) return 'Weekends'
    if (days.length === 1) return WEEKDAYS[days[0] - 1].plural

    return days.map(day => WEEKDAYS[day - 1].short).join(', ')
}

/** "Daily at 03:00", "Sundays at 04:30", "1st of the month at 05:00". */
export const describeCadence = (cadence: Cadence): string => {
    switch (cadence.frequency) {
        case 'daily':
            return `Daily at ${cadence.time}`
        case 'weekly':
            return `${describeDays(cadence.weekdays)} at ${cadence.time}`
        case 'monthly':
            return `${ordinal(cadence.dayOfMonth ?? 1)} of the month at ${cadence.time}`
    }
}

export const describeKeep = (keep: number): string =>
    keep === 1 ? '1 backup' : `${keep} backups`

const MONTHS = [
    'Jan',
    'Feb',
    'Mar',
    'Apr',
    'May',
    'Jun',
    'Jul',
    'Aug',
    'Sep',
    'Oct',
    'Nov',
    'Dec',
]

const pad = (n: number) => String(n).padStart(2, '0')

/** Days from the start of today to the start of the given day, both in UTC. */
const utcDaysFromToday = (date: Date, now: Date): number => {
    const day = Date.UTC(
        date.getUTCFullYear(),
        date.getUTCMonth(),
        date.getUTCDate()
    )
    const today = Date.UTC(
        now.getUTCFullYear(),
        now.getUTCMonth(),
        now.getUTCDate()
    )

    return Math.round((day - today) / 86_400_000)
}

/**
 * When it runs next, in UTC: "Today, 03:00", "Tomorrow, 03:00",
 * "Sun, Dec 13, 04:30", or with the year once it is not this one.
 */
export const formatRunTime = (date: Date, now: Date = new Date()): string => {
    const time = `${pad(date.getUTCHours())}:${pad(date.getUTCMinutes())}`
    const days = utcDaysFromToday(date, now)

    if (days === 0) return `Today, ${time}`
    if (days === 1) return `Tomorrow, ${time}`
    if (days === -1) return `Yesterday, ${time}`

    const weekday = WEEKDAYS[(date.getUTCDay() + 6) % 7].short
    const month = MONTHS[date.getUTCMonth()]
    const year =
        date.getUTCFullYear() === now.getUTCFullYear()
            ? ''
            : ` ${date.getUTCFullYear()}`

    return `${weekday}, ${month} ${date.getUTCDate()}${year}, ${time}`
}
