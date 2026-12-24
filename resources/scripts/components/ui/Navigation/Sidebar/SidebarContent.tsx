import { cn } from '@/utils'
import { useLingui } from '@lingui/react'
import { IconChevronLeft } from '@tabler/icons-react'
import { Link, useRouterState } from '@tanstack/react-router'
import { clsx } from 'clsx'
import { RefObject, useEffect, useLayoutEffect, useRef, useState } from 'react'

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

// Session-scoped: false until the sidebar has rendered once, so a direct page
// load / hard navigation to a deep URL doesn't play the drill animation. Resets
// naturally on a full page reload (module re-init); survives in-app remounts.
let navHasRendered = false

const trimSlash = (path: string) =>
    path.length > 1 && path.endsWith('/') ? path.slice(0, -1) : path

/**
 * The link of the page that is open, or on its way: the menu answers a click
 * at once, however long the page takes. A page on its way that has no link
 * here changes nothing until it's open.
 */
const useCurrentPath = (nav: SidebarNav) =>
    useRouterState({
        select: ({ location, matches }) => {
            const links = nav.groups.flatMap(group => group.items)
            const linkOf = (page: string) =>
                links.find(({ path, activeOptions }) => {
                    const to = trimSlash(path)

                    return (
                        page === to ||
                        (!activeOptions?.exact &&
                            (to === '/' || page.startsWith(`${to}/`)))
                    )
                })?.path

            return (
                linkOf(trimSlash(location.pathname)) ??
                linkOf(trimSlash(matches.at(-1)?.pathname ?? '/'))
            )
        },
    })

/**
 * Where the highlight is: one slab behind the links that slides to the link
 * of the page that opens. It moves only for another link, and jumps when the
 * links themselves have moved.
 */
const useHighlight = (
    listRef: RefObject<HTMLElement | null>,
    path: string | undefined
) => {
    const [highlight, setHighlight] = useState<{
        path?: string
        top: number
        moves: boolean
    } | null>(null)

    // After every render: a record's name and mark come in above the links.
    useLayoutEffect(() => {
        const link = [
            ...(listRef.current?.querySelectorAll<HTMLElement>(
                '[data-nav-path]'
            ) ?? []),
        ].find(element => element.dataset.navPath === path)

        setHighlight(current => {
            if (!link) return null
            if (current?.path === path && current?.top === link.offsetTop)
                return current

            return {
                path,
                top: link.offsetTop,
                moves: !!current && current.path !== path,
            }
        })
    })

    return highlight
}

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

    // Freeze the drill direction for the lifetime of this nav.key. Read the
    // previous depth NON-reactively (getState) so updating it doesn't re-render
    // and overwrite the animation class with the wrong direction.
    const keyRef = useRef<string | null>(null)
    const goingBackRef = useRef(false)
    const animateRef = useRef(false)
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

    const listRef = useRef<HTMLDivElement>(null)
    const currentPath = useCurrentPath(nav)
    const highlight = useHighlight(listRef, currentPath)

    // Collapsed (and not hover-expanded): labels fade out and the rail clips
    // them; icons and tiles keep their place. Classes carrying `text-hint` are
    // joined with clsx: tailwind-merge files that size as a color and would
    // drop it beside one.
    const fade = cn(
        'transition-opacity duration-140 motion-reduce:transition-none',
        collapsed && 'opacity-0'
    )

    return (
        <div
            ref={listRef}
            key={nav.key}
            className={cn(
                'relative flex flex-col gap-4',
                animate &&
                    (goingBack ? 'animate-nav-in-back' : 'animate-nav-in')
            )}
        >
            {highlight ? (
                <span
                    aria-hidden
                    data-nav-highlight
                    className={cn(
                        'bg-hover absolute inset-x-0 top-0 h-[34px] rounded-[7px]',
                        highlight.moves &&
                            'ease-drawer transition-[translate] duration-260 motion-reduce:transition-none'
                    )}
                    style={{ translate: `0 ${highlight.top}px` }}
                />
            ) : null}
            {nav.back || nav.context ? (
                <div className='flex flex-col gap-1.5'>
                    {nav.back ? (
                        <Link
                            to={nav.back.to}
                            onClick={onNavigate}
                            title={
                                collapsed ? i18n._(nav.back.label) : undefined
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
                                {i18n._(nav.back.label)}
                            </span>
                        </Link>
                    ) : null}

                    {nav.context ? (
                        <div className='flex min-w-0 items-center gap-2.5 pr-2'>
                            {nav.context.mark ?? (
                                <span className='bg-hover text-muted-foreground grid size-8 shrink-0 place-items-center rounded-[7px]'>
                                    {nav.context.icon ? (
                                        <nav.context.icon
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
                                        {navText(i18n, nav.context.title)}
                                    </bdi>
                                </span>
                                {nav.context.subtitle ? (
                                    <span className='text-hint text-muted-foreground truncate tabular-nums'>
                                        <bdi>{nav.context.subtitle}</bdi>
                                    </span>
                                ) : null}
                            </span>
                        </div>
                    ) : null}
                </div>
            ) : null}

            {nav.groups.map((group, index) => (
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
        </div>
    )
}

export default SidebarContent
