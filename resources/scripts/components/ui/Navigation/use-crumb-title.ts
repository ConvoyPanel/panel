import { useMatch } from '@tanstack/react-router'
import { useEffect } from 'react'
import { create } from 'zustand'

interface CrumbTitles {
    /** Keyed by route match id. */
    titles: Record<string, string>
    /** What an error page in the current route's place says. */
    error?: string
}

export const useCrumbTitles = create<CrumbTitles>(() => ({ titles: {} }))

/**
 * Names the current route's breadcrumb after the record it shows ("public-v4"
 * rather than "Block group"), from data the page already has. Until the title
 * is known the crumb falls back to the route's `staticData.title`, or is left
 * out when the route has none.
 */
const useCrumbTitle = (title: string | undefined) => {
    const matchId = useMatch({ strict: false, select: match => match.id })

    useEffect(() => {
        if (!title) return

        useCrumbTitles.setState(state => ({
            titles: { ...state.titles, [matchId]: title },
        }))

        return () =>
            useCrumbTitles.setState(state => {
                const { [matchId]: _, ...titles } = state.titles

                return { titles }
            })
    }, [matchId, title])
}

export default useCrumbTitle
