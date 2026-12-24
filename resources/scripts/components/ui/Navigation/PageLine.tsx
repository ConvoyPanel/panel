import { cn } from '@/utils'
import { useRouterState } from '@tanstack/react-router'
import { type CSSProperties, useEffect, useRef, useState } from 'react'

/** A page that is there sooner needs no sign that it is coming. */
const DELAY_MS = 150

/**
 * A thin line along the top of the window while a page takes a moment to open.
 * How far along it is can't be known, so it slows down as it goes and never
 * arrives before the page does.
 */
const PageLine = () => {
    const isOpening = useRouterState({
        select: state =>
            state.status === 'pending' &&
            state.resolvedLocation?.pathname !== state.location.pathname &&
            // To the router, a page behind a route that failed never arrives.
            (state.isLoading ||
                !state.matches.some(({ status }) => status === 'error')),
    })
    const line = useRef<HTMLDivElement>(null)
    // How much of the width it had when the page came, for the last stretch.
    const [reached, setReached] = useState(0)
    const [phase, setPhase] = useState<'idle' | 'running' | 'done'>('idle')

    useEffect(() => {
        if (isOpening) {
            const timer = setTimeout(() => setPhase('running'), DELAY_MS)

            return () => clearTimeout(timer)
        }

        if (line.current) {
            const { transform } = getComputedStyle(line.current)
            setReached(new DOMMatrix(transform).a)
        }
        setPhase(current => (current === 'running' ? 'done' : 'idle'))
    }, [isOpening])

    if (phase === 'idle') return null

    return (
        <div
            aria-hidden
            data-page-line={phase}
            className={
                'pointer-events-none fixed inset-x-0 top-0 z-50 h-0.5 overflow-hidden'
            }
        >
            <div
                ref={line}
                style={{ '--reached': reached } as CSSProperties}
                className={cn(
                    'bg-foreground absolute inset-0 origin-left',
                    phase === 'running'
                        ? 'animate-page-line'
                        : 'animate-page-line-done'
                )}
                onAnimationEnd={() => phase === 'done' && setPhase('idle')}
            />
        </div>
    )
}

export default PageLine
