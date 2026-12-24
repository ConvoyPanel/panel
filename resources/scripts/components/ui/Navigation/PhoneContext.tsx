import { useLingui } from '@lingui/react'
import { IconChevronLeft } from '@tabler/icons-react'
import { Link, useLocation } from '@tanstack/react-router'

import {
    SidebarNav,
    navText,
} from '@/components/ui/Navigation/Navigation.types.ts'

const trim = (path: string) =>
    path.length > 1 ? path.replace(/\/+$/, '') : path

/**
 * A phone's top bar says which server, node or user the page is about, and
 * links to its overview. The overview has the name in large type already, and
 * a section such as Settings has no name, so there it links to the list one
 * level up, like the first of the breadcrumbs wider screens have.
 */
const PhoneContext = ({ nav }: { nav: SidebarNav }) => {
    const { i18n } = useLingui()
    const path = useLocation({ select: ({ pathname }) => trim(pathname) })
    const { context, back } = nav

    if (!context?.to) return null

    const isUp = typeof context.title !== 'string' || path === trim(context.to)
    if (isUp && !back) return null

    return (
        <Link
            to={isUp ? back?.to : context.to}
            className='text-foreground focus-visible:shadow-focus short:max-md:flex -ml-2 flex h-10 min-w-0 items-center gap-1 rounded-sm font-medium outline-none sm:hidden'
        >
            <IconChevronLeft
                aria-hidden
                className='text-muted-foreground size-4 shrink-0'
                stroke={2}
            />
            {isUp && back ? (
                <span className='truncate'>{i18n._(back.label)}</span>
            ) : (
                <>
                    <span className='truncate'>
                        <bdi>{navText(i18n, context.title)}</bdi>
                    </span>
                    {context.status && (
                        <span className='ml-1.5 flex shrink-0'>
                            {context.status}
                        </span>
                    )}
                </>
            )}
        </Link>
    )
}

export default PhoneContext
