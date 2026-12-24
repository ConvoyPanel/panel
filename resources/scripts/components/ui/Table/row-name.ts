import { plain } from '@/utils/bidi.ts'
import { createContext, useContext } from 'react'

/** What a record goes by, first match first. */
const NAMES = [
    'displayName',
    'name',
    'device',
    'email',
    'address',
    'ip',
    'baseIp',
    'interface',
    'publicPort',
] as const

/**
 * The name of a table's record, for the controls every row has: "Actions for
 * web-01" and "Select web-01" can be told apart in a list of twenty.
 */
export const rowName = (record: unknown): string | undefined => {
    const values = record as Partial<Record<string, unknown>>
    const key = NAMES.find(
        name =>
            (typeof values[name] === 'string' && values[name] !== '') ||
            typeof values[name] === 'number'
    )

    return key && plain(String(values[key]))
}

const RowNameContext = createContext<string | undefined>(undefined)

export const RowNameProvider = RowNameContext.Provider
export const useRowName = () => useContext(RowNameContext)
