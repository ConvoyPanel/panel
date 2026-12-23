import { i18n } from '@lingui/core'

/** What a row sorts by. Null is no value, which goes last either way. */
export type SortValue = string | number | null | undefined

/**
 * `rows` in order of `value`, for a list that is loaded whole. Text sorts the
 * way the reader's language does, whatever its case, and rows that tie keep
 * the order they came in. Paginated lists sort on the server instead.
 */
export const sortRows = <T>(
    rows: T[],
    value: (row: T) => SortValue,
    desc: boolean
): T[] => {
    const collator = new Intl.Collator(i18n.locale || undefined, {
        numeric: true,
        sensitivity: 'base',
    })
    const isMissing = (entry: SortValue) => entry == null || entry === ''

    return rows
        .map(row => ({ row, value: value(row) }))
        .sort((left, right) => {
            const [a, b] = [left.value, right.value]
            if (isMissing(a) || isMissing(b)) {
                return Number(isMissing(a)) - Number(isMissing(b))
            }

            const order =
                typeof a === 'number' && typeof b === 'number'
                    ? a - b
                    : collator.compare(String(a), String(b))

            return desc ? -order : order
        })
        .map(entry => entry.row)
}
