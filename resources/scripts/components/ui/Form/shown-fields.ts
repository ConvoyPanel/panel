import { useEffect, useSyncExternalStore } from 'react'
import { type Control, useFormContext } from 'react-hook-form'

/*
 * The fields of each form that show their own error, so `FormErrors` can show
 * the ones no field does.
 */
const shown = new WeakMap<object, Map<string, number>>()
const listeners = new Set<() => void>()
let version = 0

const changed = () => {
    version += 1
    listeners.forEach(listener => listener())
}

const subscribe = (listener: () => void) => {
    listeners.add(listener)

    return () => void listeners.delete(listener)
}

/** Renders the caller again when a field that shows its error comes or goes. */
export const useShownFieldChanges = () =>
    useSyncExternalStore(subscribe, () => version)

/**
 * The error of `name` is on screen while the calling component is mounted.
 * `rules.*` stands for `rules` and everything under it, for a field that lists
 * the errors of its own entries.
 */
export const useShownField = (name: string) => {
    const { control } = useFormContext()

    useEffect(() => {
        const names = shown.get(control) ?? new Map<string, number>()

        shown.set(control, names)
        names.set(name, (names.get(name) ?? 0) + 1)
        changed()

        return () => {
            const count = (names.get(name) ?? 1) - 1

            if (count > 0) names.set(name, count)
            else names.delete(name)

            changed()
        }
    }, [control, name])
}

const isError = (value: object): value is { message: string } =>
    'message' in value && typeof value.message === 'string'

const isShown = (names: Map<string, number> | undefined, path: string) =>
    !!names &&
    (names.has(path) ||
        path
            .split('.')
            .some((_, index, parts) =>
                names.has(`${parts.slice(0, index + 1).join('.')}.*`)
            ))

/** The messages of a form's errors that no mounted field shows. */
export const hiddenErrors = (control: Control, errors: object): string[] => {
    const names = shown.get(control)
    const messages = new Set<string>()

    const visit = (value: unknown, path: string) => {
        if (!value || typeof value !== 'object') return
        // A field shows its own message and not those of the entries under it.
        if (isError(value)) {
            if (value.message && !isShown(names, path))
                messages.add(value.message)

            return
        }

        for (const [key, child] of Object.entries(value)) {
            if (key === 'ref') continue

            visit(child, path ? `${path}.${key}` : key)
        }
    }

    visit(errors, '')

    return [...messages]
}
