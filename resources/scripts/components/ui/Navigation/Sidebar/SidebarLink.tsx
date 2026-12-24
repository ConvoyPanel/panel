import { cn } from '@/utils'
import { IconChevronRight } from '@tabler/icons-react'
import { Link, LinkOptions } from '@tanstack/react-router'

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

/**
 * A 34px nav link, 44px under a finger: 17px icon, 10px gap, label. Active is
 * ink 500 text over the hover gray, which SidebarContent draws; at rest it is
 * the secondary color, and hover only darkens the text.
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
    const fade = cn(
        'transition-opacity duration-140 motion-reduce:transition-none',
        collapsed && 'opacity-0'
    )

    return (
        <Link
            to={to}
            data-nav-path={to}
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
