import { i18n } from '@lingui/core'
import { t } from '@lingui/core/macro'

/** What goes between names in a list: `CPU, memory` in most languages, `CPU、内存` in Chinese. */
export const listSeparator = () => (i18n.locale.startsWith('zh') ? '、' : ', ')

/** "CPU, memory and disk" */
export const joinList = (names: string[]): string => {
    if (names.length < 2) return names[0] ?? ''

    const rest = names.slice(0, -1).join(listSeparator())
    const last = names[names.length - 1]

    return t`${rest} and ${last}`
}

export interface ListChange {
    add: string[]
    remove: string[]
}

/** What turns `from` into `to`, for saving an edit without the rest of the list. */
export const listChange = (from: string[], to: string[]): ListChange => ({
    add: to.filter(item => !from.includes(item)),
    remove: from.filter(item => !to.includes(item)),
})

export const applyListChange = (
    list: string[],
    { add, remove }: ListChange
): string[] => [...new Set([...list, ...add])].filter(i => !remove.includes(i))
