import { createContext, useContext, useEffect, useState } from 'react'

const SELECTABLE = '[cmdk-item]:not([aria-disabled=true])'

/**
 * Keeps a row highlighted. cmdk highlights the first one when the query
 * changes; rows the server searched for arrive after that, and Enter would do
 * nothing. It also names the highlighted row only after an arrow key, so the
 * row's id is read here for `aria-activedescendant`.
 *
 * `count` is how many rows can be picked, or null while there is nothing to say
 * about them: rows are loading, or nothing was typed.
 */
export const useActiveRow = (root: HTMLElement | null) => {
    const [value, setValue] = useState<string>()
    const [activeId, setActiveId] = useState<string>()
    const [results, setResults] = useState<string | number | null>(null)

    useEffect(() => {
        if (!root) return

        const update = () => {
            const active = root.querySelector(
                '[cmdk-item][aria-selected=true]:not([aria-disabled=true])'
            )
            const rows = root.querySelectorAll(SELECTABLE)
            const query = root.querySelector<HTMLInputElement>('[cmdk-input]')

            if (!active && rows[0]) {
                setValue(rows[0].getAttribute('data-value') ?? undefined)
            }

            setActiveId(active?.id)
            setResults(
                query?.value
                    ? rows.length ||
                          (root.querySelector('[cmdk-empty]')?.textContent ??
                              null)
                    : null
            )
        }

        update()

        const observer = new MutationObserver(update)
        observer.observe(root, {
            childList: true,
            subtree: true,
            attributes: true,
            attributeFilter: ['aria-selected', 'aria-disabled'],
        })

        return () => observer.disconnect()
    }, [root])

    return { value, setValue, activeId, results }
}

const ActiveRowContext = createContext<string | undefined>(undefined)

export const ActiveRowProvider = ActiveRowContext.Provider
export const useActiveRowId = () => useContext(ActiveRowContext)
