import { isolate } from '@/utils/bidi.ts'
import { useLingui } from '@lingui/react'
import { useRouterState } from '@tanstack/react-router'
import { useEffect } from 'react'

const useTitle = (middleText?: string) => {
    const { i18n } = useLingui()
    const matches = useRouterState({
        select: state => {
            return state.matches
        },
    })

    const titles = matches
        .map(match => match.staticData?.title)
        .filter(title => title !== undefined)
        .map(title => i18n._(title))
        .reverse()

    if (titles.length > 1) {
        titles.pop()
    }

    // The record's own name, so it can't reorder the rest of the title.
    if (middleText) {
        titles.push(isolate(middleText))
    }

    titles.push('Convoy')

    useEffect(() => {
        document.title = titles.join(' | ')
    }, [titles, middleText])
}

export default useTitle
