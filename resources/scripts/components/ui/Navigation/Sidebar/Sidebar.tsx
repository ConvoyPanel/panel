import { cn } from '@/utils'
import { useLingui } from '@lingui/react/macro'
import { IconLayoutSidebar } from '@tabler/icons-react'

import { SidebarNav } from '@/components/ui/Navigation/Navigation.types.ts'
import BrandLink from '@/components/ui/Navigation/Sidebar/BrandLink.tsx'
import SidebarContent from '@/components/ui/Navigation/Sidebar/SidebarContent.tsx'
import useSidebarStore from '@/components/ui/Navigation/Sidebar/use-sidebar-store.ts'

interface Props {
    nav: SidebarNav
}

/**
 * The desktop sidebar: 240px, or a 52px icon rail when collapsed. It sits on the
 * page's own white with no border; the content panel beside it is what carries
 * an edge. Padding is 14px 10px 10px, with 16px between the mark, the context
 * block, each group and the toggle at the bottom.
 *
 * A phone on its side is wide enough for it and shows three of its links, so it
 * gets the drawer instead (SidebarToggle).
 *
 * The width animates 240ms on the drawer curve and the labels fade in 140ms
 * (the Motion board); both drop to nothing under prefers-reduced-motion.
 */
const Sidebar = ({ nav }: Props) => {
    const { t } = useLingui()
    const collapsed = useSidebarStore(state => state.collapsed)
    const toggleCollapsed = useSidebarStore(state => state.toggleCollapsed)
    const railHovered = useSidebarStore(state => state.railHovered)
    const setRailHovered = useSidebarStore(state => state.setRailHovered)

    // Hover-expand state lives in the store so it survives the layout remount on
    // navigation (clicking a link while hovering the rail must not snap it shut).
    // Hovering the collapsed rail opens it over the panel rather than pushing
    // the panel aside, so the page underneath never reflows.
    const expanded = !collapsed || railHovered

    const width =
        'ease-drawer transition-[width] duration-240 motion-reduce:transition-none'

    return (
        <aside
            className={cn(
                'short:hidden hidden shrink-0 sm:block',
                width,
                collapsed ? 'w-[52px]' : 'w-60'
            )}
        >
            <div
                onMouseEnter={() => collapsed && setRailHovered(true)}
                onMouseLeave={() => setRailHovered(false)}
                className={cn(
                    'bg-sidebar fixed top-(--app-bar) bottom-0 left-0 z-40 flex flex-col gap-4 overflow-hidden px-2.5 pt-3.5 pb-2.5',
                    width,
                    expanded ? 'w-60' : 'w-[52px]',
                    collapsed && railHovered ? 'shadow-glass' : null
                )}
            >
                <BrandLink collapsed={!expanded} />

                {/*
                 * The links scroll on a short window; the toggle stays put. The
                 * negative margins hand the scroll box the sidebar's padding and
                 * 4px of the gaps back as padding of its own, so the 4px focus
                 * halo of an edge link is not clipped by it.
                 */}
                <nav
                    data-main-nav
                    aria-label={t`Main`}
                    className='no-scrollbar scroll-fade-y -mx-2.5 -my-1 flex min-h-0 flex-1 flex-col overflow-x-hidden overflow-y-auto px-2.5 py-1'
                >
                    <SidebarContent nav={nav} collapsed={!expanded} />
                </nav>

                <button
                    type='button'
                    onClick={toggleCollapsed}
                    aria-label={
                        collapsed ? t`Expand sidebar` : t`Collapse sidebar`
                    }
                    aria-expanded={!collapsed}
                    title={collapsed ? t`Expand sidebar` : t`Collapse sidebar`}
                    className='text-muted-foreground hover:text-foreground focus-visible:shadow-focus grid size-8 shrink-0 place-items-center rounded-[7px] outline-none'
                >
                    <IconLayoutSidebar
                        aria-hidden
                        className='size-[17px]'
                        stroke={1.75}
                    />
                </button>
            </div>
        </aside>
    )
}

export default Sidebar
