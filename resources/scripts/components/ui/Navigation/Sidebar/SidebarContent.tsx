import { cn } from '@/utils'
import { useLingui } from '@lingui/react'
import { IconChevronLeft } from '@tabler/icons-react'
import { Link } from '@tanstack/react-router'
import { clsx } from 'clsx'
import { useEffect, useLayoutEffect, useRef, useState } from 'react'

import {
    SidebarNav,
    navText,
} from '@/components/ui/Navigation/Navigation.types.ts'
import SidebarLink from '@/components/ui/Navigation/Sidebar/SidebarLink.tsx'
import useSidebarStore from '@/components/ui/Navigation/Sidebar/use-sidebar-store.ts'

interface Props {
    nav: SidebarNav
    collapsed?: boolean
    onNavigate?: () => void
}

interface ExitingNav {
    nav: SidebarNav
    goingBack: boolean
}

// Session-scoped: false until the sidebar has rendered once, so a direct page
// load / hard navigation to a deep URL doesn't play the drill animation. Resets
// naturally on a full page reload (module re-init); survives in-app remounts.
let navHasRendered = false

/**
 * The scrollable body of the sidebar: for a drilled-in nav, a context block (a
 * back link, then the resource's mark on a neutral tile with its name and one
 * line under it), then the grouped links, 16px apart. Keyed on `nav.key` so
 * drilling between depths replays the subtle enter animation: from the right
 * going deeper, from the left going back.
 */
const SidebarContent = ({ nav, collapsed, onNavigate }: Props) => {
    const { i18n } = useLingui()
    const depth = nav.back ? 1 : 0
    const [exitingNav, setExitingNav] = useState<ExitingNav | null>(null)

    // Freeze the drill direction for the lifetime of this nav.key. Read the
    // previous depth NON-reactively (getState) so updating it doesn't re-render
    // and overwrite the animation class with the wrong direction.
    const keyRef = useRef<string | null>(null)
    const goingBackRef = useRef(false)
    const animateRef = useRef(false)
    const previousNavRef = useRef<SidebarNav | null>(null)
    const exitTimeoutRef = useRef<ReturnType<typeof setTimeout> | null>(null)
    if (keyRef.current !== nav.key) {
        goingBackRef.current = depth < useSidebarStore.getState().lastDepth
        animateRef.current = navHasRendered
        navHasRendered = true
        keyRef.current = nav.key
    }
    const goingBack = goingBackRef.current
    const animate = animateRef.current

    useEffect(() => {
        useSidebarStore.getState().setLastDepth(depth)
    }, [nav.key, depth])

    useLayoutEffect(() => {
        const previousNav = previousNavRef.current

        if (previousNav && previousNav.key !== nav.key && animate) {
            if (exitTimeoutRef.current) {
                clearTimeout(exitTimeoutRef.current)
            }

            setExitingNav({ nav: previousNav, goingBack })
            exitTimeoutRef.current = setTimeout(() => {
                setExitingNav(null)
                exitTimeoutRef.current = null
            }, 300)
        }

        previousNavRef.current = nav
    }, [animate, goingBack, nav])

    useEffect(
        () => () => {
            if (exitTimeoutRef.current) {
                clearTimeout(exitTimeoutRef.current)
            }
        },
        []
    )

    // Collapsed (and not hover-expanded): labels fade out and the rail clips
    // them; icons and tiles keep their place. Classes carrying `text-hint` are
    // joined with clsx: tailwind-merge files that size as a color and would
    // drop it beside one.
    const fade = cn(
        'transition-opacity duration-140 motion-reduce:transition-none',
        collapsed && 'opacity-0'
    )

    const content = (contentNav: SidebarNav) => (
        <>
            {contentNav.back || contentNav.context ? (
                <div className='flex flex-col gap-1.5'>
                    {contentNav.back ? (
                        <Link
                            to={contentNav.back.to}
                            onClick={onNavigate}
                            title={
                                collapsed
                                    ? i18n._(contentNav.back.label)
                                    : undefined
                            }
                            className={clsx(
                                'text-hint text-muted-foreground hover:text-foreground ease-drawer focus-visible:shadow-focus flex h-[26px] items-center gap-1.5 self-start rounded-[7px] whitespace-nowrap transition-[padding] duration-240 outline-none motion-reduce:transition-none pointer-coarse:h-9',
                                // 6px open; 9px collapsed centers the 14px
                                // chevron in the rail's 32px column.
                                collapsed ? 'px-[9px]' : 'px-1.5'
                            )}
                        >
                            <IconChevronLeft
                                aria-hidden
                                className='size-3.5 shrink-0'
                                stroke={2}
                            />
                            <span className={fade}>
                                {i18n._(contentNav.back.label)}
                            </span>
                        </Link>
                    ) : null}

                    {contentNav.context ? (
                        <div className='flex min-w-0 items-center gap-2.5 pr-2'>
                            {contentNav.context.mark ?? (
                                <span className='bg-hover text-muted-foreground grid size-8 shrink-0 place-items-center rounded-[7px]'>
                                    {contentNav.context.icon ? (
                                        <contentNav.context.icon
                                            aria-hidden
                                            className='size-[21px]'
                                            stroke={1.75}
                                        />
                                    ) : null}
                                </span>
                            )}
                            <span
                                className={cn(
                                    'flex min-w-0 flex-col whitespace-nowrap',
                                    fade
                                )}
                            >
                                <span className='text-foreground truncate font-medium'>
                                    <bdi>
                                        {navText(
                                            i18n,
                                            contentNav.context.title
                                        )}
                                    </bdi>
                                </span>
                                {contentNav.context.subtitle ? (
                                    <span className='text-hint text-muted-foreground truncate tabular-nums'>
                                        <bdi>{contentNav.context.subtitle}</bdi>
                                    </span>
                                ) : null}
                            </span>
                        </div>
                    ) : null}
                </div>
            ) : null}

            {contentNav.groups.map((group, index) => (
                <div
                    key={group.label?.id ?? `group-${index}`}
                    role={group.label ? 'group' : undefined}
                    aria-label={group.label && i18n._(group.label)}
                    className='flex flex-col gap-px'
                >
                    {/*
                     * 26px in both widths so collapsing never moves a link;
                     * collapsed, the label fades out and a hairline fades in
                     * where it was. A group without a label keeps the empty
                     * row at 0px, as the boards do, so the column's 1px gap
                     * still sits above its first link.
                     */}
                    <div
                        className={cn(
                            'relative shrink-0',
                            group.label ? 'h-[26px]' : 'h-0'
                        )}
                    >
                        {group.label ? (
                            <>
                                <span
                                    aria-hidden
                                    className={clsx(
                                        'text-hint text-faint absolute top-0 left-2 whitespace-nowrap',
                                        fade
                                    )}
                                >
                                    {i18n._(group.label)}
                                </span>
                                <span
                                    aria-hidden
                                    className={cn(
                                        'bg-hairline absolute inset-x-1 top-[9px] h-px transition-opacity duration-140 motion-reduce:transition-none',
                                        collapsed ? 'opacity-100' : 'opacity-0'
                                    )}
                                />
                            </>
                        ) : null}
                    </div>
                    {group.items.map(item => (
                        <SidebarLink
                            key={item.path}
                            to={item.path}
                            icon={item.icon}
                            label={i18n._(item.label)}
                            badge={item.badge && i18n._(item.badge)}
                            drilldown={item.drilldown}
                            collapsed={collapsed}
                            activeOptions={item.activeOptions}
                            onNavigate={onNavigate}
                        />
                    ))}
                </div>
            ))}
        </>
    )

    return (
        <div className='relative flex flex-col'>
            {exitingNav ? (
                <div
                    aria-hidden='true'
                    className={cn(
                        'pointer-events-none absolute inset-x-0 top-0 z-10 flex flex-col gap-4',
                        exitingNav.goingBack
                            ? 'animate-nav-out-back'
                            : 'animate-nav-out'
                    )}
                >
                    {content(exitingNav.nav)}
                </div>
            ) : null}

            <div
                key={nav.key}
                className={cn(
                    'flex flex-col gap-4',
                    animate &&
                        (goingBack ? 'animate-nav-in-back' : 'animate-nav-in')
                )}
            >
                {content(nav)}
            </div>
        </div>
    )
}

export default SidebarContent
