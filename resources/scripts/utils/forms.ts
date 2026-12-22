import type { FieldValues } from 'react-hook-form'

/**
 * For `form.reset` when the record behind an open form changes: the fields
 * being edited keep what was typed, and the rest take the new values.
 */
export const keepEdits = {
    keepDirtyValues: true,
    keepDirty: true,
    keepErrors: true,
}

/**
 * The fields of a flat form that were edited. A settings form that sends them
 * all writes back whatever it loaded, which undoes a change saved elsewhere
 * since. Read `dirtyFields` while rendering: react-hook-form only keeps it up
 * to date for a component that does.
 */
export const pickDirty = <T extends FieldValues>(
    values: T,
    dirtyFields: Partial<Record<keyof T, unknown>>
): Partial<T> =>
    Object.fromEntries(
        Object.entries(values).filter(([name]) => dirtyFields[name])
    ) as Partial<T>
