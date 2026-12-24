import { cn } from '@/utils'
import { ReactNode, useEffect, useRef, useState } from 'react'

interface Props {
    title: string
    /**
     * @deprecated Not rendered. Pages carry no subtitle under the title
     * (handoff, Copy); anything worth keeping belongs in the form itself.
     */
    subtitle?: ReactNode
    /** Submit and cancel/discard, rendered right-aligned. */
    actions: ReactNode
}

/**
 * The sticky title + actions bar for a full-page form — node create, node
 * settings, server create — so the primary action is always in reach however
 * long the form runs.
 *
 * At rest it is the page heading. Once the form starts passing under it, it
 * turns into the Frost board's page header: a 48px glass band the width of
 * the content column, ruled off with a hairline, and the title eases down to
 * 14px. The bar keeps one height throughout so nothing below it moves. Where
 * the buttons would leave no room for a title, it has a line of its own.
 */
const FormToolbar = ({ title, actions }: Props) => {
    const barRef = useRef<HTMLDivElement>(null)
    const sentinelRef = useRef<HTMLDivElement>(null)
    const [stuck, setStuck] = useState(false)

    /*
     * Watch a hairline sentinel sitting at the bar's resting position to learn
     * when the bar has actually left the flow and started overlapping content.
     * An observer rather than a scroll handler so this doesn't re-render on
     * every frame of a scroll.
     */
    useEffect(() => {
        const bar = barRef.current
        const sentinel = sentinelRef.current

        if (!bar || !sentinel) return

        let observer: IntersectionObserver | undefined

        const observe = () => {
            observer?.disconnect()

            // The pin offset is responsive (under the Header below sm, at the top from sm up),
            // so read it back off the element instead of restating the
            // breakpoint here and letting the two drift apart.
            const offset = parseFloat(getComputedStyle(bar).top) || 0

            observer = new IntersectionObserver(
                ([entry]) => setStuck(!entry.isIntersecting),
                { rootMargin: `-${offset}px 0px 0px 0px` }
            )

            observer.observe(sentinel)
        }

        observe()
        window.addEventListener('resize', observe)

        return () => {
            observer?.disconnect()
            window.removeEventListener('resize', observe)
        }
    }, [])

    return (
        <>
            {/* h-px so the observer has a non-zero box to intersect, -mb-px so
                it costs the layout nothing. */}
            <div ref={sentinelRef} aria-hidden className={'-mb-px h-px'} />
            {/*
             * 14 clears the global Header, which is `sticky h-14` below sm;
             * from sm up it is `static`, so we pin to the top there.
             */}
            <div
                ref={barRef}
                data-stuck={stuck || undefined}
                className={cn(
                    'group/toolbar sticky top-[calc(--spacing(14)+var(--app-bar))] z-10 flex min-h-12 flex-wrap content-center items-center justify-end gap-x-3 gap-y-1 py-1 sm:top-(--app-bar)',
                    /*
                     * The glass is a pseudo-element bleeding out to the edges
                     * of the content column (AppLayout's `<main>`, the nearest
                     * `@container`), 1px short so the panel's ring still shows.
                     * The bar itself is only as wide as the form, and cards
                     * scrolling under it would otherwise show at its sides.
                     * The bar is sticky, hence already positioned: no
                     * `relative`, which would fight the `sticky` class.
                     */
                    'before:pointer-events-none before:absolute before:inset-y-0 before:right-[calc((100%_-_100cqw)/2_+_1px)] before:left-[calc((100%_-_100cqw)/2_+_1px)] before:-z-10',
                    'before:bg-(--glass) before:shadow-[inset_0_-1px_0_var(--hairline)] before:backdrop-blur-[18px] before:backdrop-saturate-[170%]',
                    'before:opacity-0 before:transition-opacity before:duration-200 data-stuck:before:opacity-100 motion-reduce:before:transition-none'
                )}
            >
                <h1
                    className={cn(
                        'text-foreground text-figure sm:text-heading min-w-0 shrink grow basis-20 truncate font-medium max-[359px]:text-sm max-[359px]:whitespace-normal',
                        // Down to 14px once stuck. The size itself moves rather
                        // than a scale, so a title cut short on a phone gets
                        // the room back as it shrinks.
                        'group-data-stuck/toolbar:text-sm group-data-stuck/toolbar:tracking-normal',
                        'ease-drawer transition-[font-size,line-height,letter-spacing] duration-200 motion-reduce:transition-none'
                    )}
                >
                    {title}
                </h1>
                <div className={'flex shrink-0 items-center gap-2'}>
                    {actions}
                </div>
            </div>
        </>
    )
}

export default FormToolbar
