import AccountMenu from '@/components/ui/Navigation/AccountMenu.tsx'
import Breadcrumbs from '@/components/ui/Navigation/Breadcrumbs.tsx'
import NavSearch from '@/components/ui/Navigation/NavSearch.tsx'
import { SidebarNav } from '@/components/ui/Navigation/Navigation.types.ts'
import PhoneContext from '@/components/ui/Navigation/PhoneContext.tsx'
import SidebarToggle from '@/components/ui/Navigation/SidebarToggle.tsx'

interface Props {
    nav: SidebarNav
}

/**
 * The top bar: breadcrumbs on the left, search and the account avatar on the
 * right. From `sm` up it is 52px, sits on the page's white with no border, and
 * scrolls away with the page.
 *
 * Below `sm` it stays what it was: a 56px bar pinned to the top, opaque and
 * ruled off, holding the drawer button and, inside a server, a node or a user,
 * its name (`PhoneContext`). `FormToolbar` pins itself under it there, so the
 * height is load-bearing. `--app-bar` is the bar above both, if there is one.
 */
const Header = ({ nav }: Props) => {
    // shrink-0: as a flex child of AppLayout's column, this would otherwise give
    // up a pixel or two of its height whenever the content below it cannot
    // shrink, leaving a sliver between it and any sticky bar pinned under it.
    return (
        <header
            data-vt-bar
            className='bg-background short:pl-4 sticky top-(--app-bar) z-30 flex h-14 shrink-0 items-center gap-4 border-b px-4 sm:static sm:h-13 sm:border-0 sm:pr-2 sm:pl-3'
        >
            <SidebarToggle nav={nav} />
            <PhoneContext nav={nav} />
            <Breadcrumbs nav={nav} />
            <div className='ml-auto flex shrink-0 items-center gap-3'>
                <NavSearch nav={nav} />
                <AccountMenu />
            </div>
        </header>
    )
}

export default Header
