import { cn } from '@/utils'
import { IconChevronRight } from '@tabler/icons-react'
import { Link, LinkOptions, useRouterState } from '@tanstack/react-router'

import { TablerIcon } from '@/lib/tabler.ts'

interface Props {
    to: string
    icon: TablerIcon
    label: string
    activeOptions?: LinkOptions['activeOptions']
    badge?: string
    drilldown?: boolean
    collapsed?: boolean
    className?: string
    onNavigate?: () => void
}

const trimSlash = (path: string) =>
    path.length > 1 && path.endsWith('/') ? path.slice(0, -1) : path

/**
 * A 34px nav link, 44px under a finger: 17px icon, 10px gap, label. Active is the hover gray with
 * ink 500 text; at rest it is the secondary color, and hover only darkens the
 * text.
 *
 * Collapsing to the 52px rail leaves a 32px column, so the padding steps from 8
 * to 7.5 to center the icon, animating with the width; the label fades in
 * 140ms and is clipped by the rail.
 */
const SidebarLink = ({
    to,
    icon: Icon,
    label,
    activeOptions,
    badge,
    drilldown,
    collapsed,
    className,
    onNavigate,
}: Props) => {
    // The slab marks the page that is on screen, so it follows the committed
    // route. The link's own active state follows the URL, which changes as
    // soon as a navigation starts: the label darkens at the click, and the
    // slab moves when the page does (lib/view-transitions.ts animates it).
    const page = useRouterState({
        select: state =>
            trimSlash(
                state.matches[state.matches.length - 1]?.pathname ??
                    state.location.pathname
            ),
    })
    const path = trimSlash(to)
    const current =
        page === path ||
        (!activeOptions?.exact && (path === '/' || page.startsWith(`${path}/`)))

    const fade = cn(
        'transition-opacity duration-140 motion-reduce:transition-none',
        collapsed && 'opacity-0'
    )

    return (
        <Link
            to={to}
            activeOptions={activeOptions}
            onClick={onNavigate}
            title={collapsed ? label : undefined}
            className={cn(
                'hover:text-foreground ease-drawer focus-visible:shadow-focus relative isolate flex h-[34px] w-full shrink-0 items-center gap-2.5 rounded-[7px] whitespace-nowrap transition-[padding] duration-240 outline-none motion-reduce:transition-none pointer-coarse:h-11',
                collapsed ? 'px-[7.5px]' : 'px-2',
                className
            )}
            inactiveProps={{
                className: 'text-muted-foreground',
            }}
            activeProps={{
                className: 'text-foreground font-medium',
            }}
        >
            {/* Its own element behind the content, so it can travel. */}
            {current ? (
                <span
                    aria-hidden
                    data-nav-highlight
                    className='bg-hover absolute inset-0 -z-10 rounded-[7px]'
                />
            ) : null}
            <Icon
                aria-hidden
                className={'size-[17px] shrink-0'}
                stroke={1.75}
            />
            <span className={cn('min-w-0 flex-1 truncate', fade)}>{label}</span>
            {badge ? (
                <span
                    className={cn(
                        'bg-hover text-muted-foreground rounded-full px-1.5 text-xs font-medium',
                        fade
                    )}
                >
                    {badge}
                </span>
            ) : null}
            {drilldown ? (
                <IconChevronRight
                    aria-hidden
                    className={cn('text-faint size-3.5 shrink-0', fade)}
                />
            ) : null}
        </Link>
    )
}

export default SidebarLink
