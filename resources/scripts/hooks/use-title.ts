import { isolate } from '@/utils/bidi.ts'
import { useRouterState } from '@tanstack/react-router'
import { useEffect } from 'react'

const useTitle = (middleText?: string) => {
    const matches = useRouterState({
        select: state => {
            return state.matches
        },
    })

    const titles = matches
        .filter(match => match.staticData?.title)
        .map(match => match.staticData.title as string)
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
