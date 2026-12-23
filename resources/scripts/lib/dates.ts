import { i18n } from '@lingui/core'

// Short dates whose word order depends on the language: "Dec 3" is "3. Dez." in German and
// "12月3日" in Chinese. date-fns has no format for these; use its `PP` and `PPp` for full dates.
const formatter = (options: Intl.DateTimeFormatOptions) => (date: Date) =>
    new Intl.DateTimeFormat(i18n.locale, options).format(date)

/** "Dec 3" */
export const formatDay = formatter({ month: 'short', day: 'numeric' })

/** "Dec 3, 14:05" */
export const formatDayTime = formatter({
    month: 'short',
    day: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
    hourCycle: 'h23',
})

/** "Dec 2026" */
export const formatMonth = formatter({ month: 'short', year: 'numeric' })
