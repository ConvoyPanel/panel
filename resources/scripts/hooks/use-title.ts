import { plain } from '@/utils/bidi.ts'
import { useLingui } from '@lingui/react'
import { useRouterState } from '@tanstack/react-router'
import { useEffect } from 'react'

import { navText } from '@/components/ui/Navigation/Navigation.types.ts'
import { useCrumbTitles } from '@/components/ui/Navigation/use-crumb-title.ts'

/** What the current page and the layouts around it are called, the page first. */
export const usePageNames = (): string[] => {
    const { i18n } = useLingui()
    const matches = useRouterState({ select: state => state.matches })
    const named = useCrumbTitles(state => state.titles)

    return matches
        .map(match => named[match.id] ?? match.staticData?.title)
        .filter(title => title !== undefined)
        .map(title => plain(navText(i18n, title)))
        .reverse()
}

/**
 * Titles the tab after the page: "Storages | pve-ams-02 | Convoy". The parts
 * are the route titles, or a record's own name where the page supplies one
 * (`useCrumbTitle`), then `subject`: the record a whole layout is about.
 */
const useTitle = (subject?: string) => {
    const error = useCrumbTitles(state => state.error)
    const titles = usePageNames()

    if (titles.length > 1) {
        titles.pop()
    }

    if (subject) {
        titles.push(plain(subject))
    }

    const title = [...(error ? [error] : new Set(titles)), 'Convoy'].join(' | ')

    useEffect(() => {
        document.title = title
    }, [title])
}

/** The title while an error page stands in for a page, layouts included. */
export const useErrorTitle = (error: string) => {
    useTitle()

    useEffect(() => {
        useCrumbTitles.setState({ error })

        return () => useCrumbTitles.setState({ error: undefined })
    }, [error])
}

export default useTitle
